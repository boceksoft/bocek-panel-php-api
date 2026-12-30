<?php

declare(strict_types=1);

namespace App\Controller;

use App\Core\HttpException;
use App\Support\HomesCode;
use App\Support\HomesDiscountTypes;
use App\Support\HomesExtraFields;
use PDO;

/*
 * Homes management detay kaynağı.
 * Eski emlak_duzenle.asp ekranının okuduğu recordset'leri JSON olarak listeler.
 */
final class HomesManagementDetailController extends Controller
{
    /**
     * Emlak yönetimi detay verilerini listeler.
     *
     * @Get
     * @query id int required Emlak kimliği
     */
    public function index(): void
    {
        $id = (int) $this->request->query('id', 0);
        if ($id <= 0) {
            throw new HttpException('Lütfen geçerli bir emlak ID gönderin.', 'VALIDATION', 422);
        }

        $siteId = max(1, (int) $this->request->query('site', 1));
        $pdo = $this->db->pdo();
        $hasNewRegionColumn = $this->columnExists($pdo, 'dbo', 'homes', 'n_emlak_bolgesi');
        $newRegionSelect = $hasNewRegionColumn
            ? "(SELECT baslik FROM destinations WHERE destinations.id = homes.n_emlak_bolgesi) AS n_emlak_bolgesi_baslik,"
            : "CAST(NULL AS int) AS n_emlak_bolgesi,
                CAST(NULL AS nvarchar(255)) AS n_emlak_bolgesi_baslik,";

        $rs = $this->fetchOne(
            $pdo,
            "SELECT
                (SELECT ad FROM kullanici WHERE yetki = 2 AND homes.evsahibi = kullanici.id) AS evsadi,
                (SELECT soyad FROM kullanici WHERE yetki = 2 AND homes.evsahibi = kullanici.id) AS evssoyadi,
                (SELECT tel FROM kullanici WHERE yetki = 2 AND homes.evsahibi = kullanici.id) AS evstel,
                (SELECT baslik FROM tip WHERE tip.id = homes.emlak_tipi) AS emlak_tipi_baslik,
                (SELECT baslik FROM destinations WHERE destinations.id = homes.emlak_bolgesi) AS emlak_bolgesi_baslik,
                {$newRegionSelect}
                *,
                CONVERT(varchar, tarih, 104) AS tarih,
                CONVERT(datetime, yayinlama_tarihi) AS t,
                ISNULL(giris_saat, 0) AS giris_saat,
                ISNULL(cikis_saat, 0) AS cikis_saat
             FROM homes
             WHERE id = :id",
            [':id' => $id]
        );

        if (!$rs) {
            throw new HttpException('Belirtilen ID ile emlak bulunamadı.', 'NOT_FOUND', 404);
        }

        $rawRs = $rs;
        $rs = $this->withoutS2Fields($rs);
        $evSahibi = [];
        if ((int) ($rs['evsahibi'] ?? 0) > 0) {
            $evSahibi = $this->fetchOne($pdo, 'SELECT * FROM kullanici WHERE id = :id', [':id' => (int) $rs['evsahibi']]);
            if (!is_array($evSahibi)) {
                $evSahibi = [];
            }
        }

        $tipCat0Aktif = $this->fetchAll($pdo, 'SELECT * FROM tip WHERE cat = 0 AND aktif = 1 ORDER BY baslik ASC');
        $images = $this->fetchAll(
            $pdo,
            "SELECT UploadId, filename, aciklama, sira
             FROM upload
             WHERE islm = 'emlak' AND islm_id = :id
             ORDER BY sira ASC",
            [':id' => $id]
        );
        $mesafelerValues = $this->fetchAll(
            $pdo,
            "SELECT
                m.id,
                m.mesafelerId,
                me.baslik AS Baslik,
                m.aciklama AS Aciklama,
                m.deger AS Mesafe
             FROM mesafelerValues m
             INNER JOIN mesafeler me ON me.id = m.mesafelerId
             WHERE m.homesId = :id
             ORDER BY me.siralama ASC",
            [':id' => $id]
        );
        $konum = $this->konumHiyerarsi($pdo, (int) ($rs['emlak_bolgesi'] ?? 0), $this->firstValueFrom($rs, ['emlak_bolgesi_baslik']));
        $nKonum = $this->konumHiyerarsi($pdo, (int) ($rs['n_emlak_bolgesi'] ?? 0), $this->firstValueFrom($rs, ['n_emlak_bolgesi_baslik']));
        $selectedBakimci = $this->selectedBakimci($pdo, $rs);
        $this->response->success([
            'genelBilgiler' => [
                'temelBilgiler' => [
                    // homes_code target baslik: baslik ev kodudur, villa adi homes.villaadi'de.
                    'villa_adi' => $this->firstValueFrom($rs, HomesCode::nameColumns($this->app)),
                    'ev_kodu' => $this->firstValueFrom($rs, ['evkodu']),
                    'kisa_aciklama' => $this->firstValueFrom($rs, ['kisa_icerik']),
                    'emlak_tipi_baslik' => $this->firstValueFrom($rs, ['emlak_tipi_baslik']),
                    'arr' => $this->onlyBaslik($tipCat0Aktif),
                ],
                'altKategoriler' => [
                    'kategori' => $this->fetchTipKategori($pdo, $tipCat0Aktif, $rs),
                ],
                'villaDetaylari' => [
                    'kapasite' => $this->firstValueFrom($rs, ['kisi']),
                    'yatak_odasi_sayisi' => $this->firstValueFrom($rs, ['yatak_odasi']),
                    'yatak_sayisi' => $this->firstValueFrom($rs, ['yatak_sayisi']),
                    'banyo_sayisi' => $this->firstValueFrom($rs, ['banyo']),
                ],
                'konaklamaKurallari' => [
                    'giris_saati' => $this->firstValueFrom($rs, ['giris_saat']),
                    'cikis_saati' => $this->firstValueFrom($rs, ['cikis_saat']),
                    'iptal_sarti' => $this->firstValueFrom($rs, ['iptal_politikasi', 'ozel_sartlar']),
                ],
                'iletisimBilgileri' => [
                    'bakimciBilgisi' => [
                        'id' => (int) ($selectedBakimci['id'] ?? 0),
                        'ad_soyad' => $this->firstValueFrom($rs, ['bakimciad']) !== ''
                            ? $this->firstValueFrom($rs, ['bakimciad'])
                            : (string) ($selectedBakimci['name'] ?? ''),
                        'telefon' => $this->firstValueFrom($rs, ['bakimcitel']) !== ''
                            ? $this->firstValueFrom($rs, ['bakimcitel'])
                            : (string) ($selectedBakimci['phone'] ?? ''),
                        'eposta' => (string) ($selectedBakimci['email'] ?? ''),
                        'adres' => (string) ($selectedBakimci['address'] ?? ''),
                    ],
                    'evSahibiBilgisi' => [
                        'ad_soyad' => $this->ownerFullName($evSahibi, $rs),
                        'telefon' => $this->firstValueFrom(array_merge($rs, $evSahibi), ['tel', 'evstel']),
                        'eposta' => $this->firstValueFrom($evSahibi, ['email', 'eposta', 'mail']),
                        'adres' => $this->firstValueFrom($evSahibi, ['adres', 'address']),
                    ],
                    // Giris bilgilendirmesi gibi ev sahibi mesajlarinin alicisi: evsahibi (varsayilan) | bakimci.
                    'bilgilendirme_kisisi' => (int) ($rs['bilgilendirme_kisisi'] ?? 0) === 1 ? 'bakimci' : 'evsahibi',
                    'whatsapp_grup_adi' => $this->firstValueFrom($rs, $this->whatsappColumnCandidates()),
                    'yetkili_firma_adi' => $this->firstValueFrom($rs, ['yetkilifirma']),
                ],
                'yoneticiBilgileri' => [
                    // Panel homes.not kullaniyor; not2 sadece eski yeni-ekran kayitlari icin yedek.
                    'ilan_notlari' => $this->firstValueFrom($rs, ['not', 'not2']),
                ],
                'belgeBilgileri' => $this->belgeBilgileri($pdo, $id),
                'detayliAciklama' => [
                    'icerik' => $this->firstValueFrom($rs, ['icerik']),
                ],
            ],
            'ozelliklerVeOlanaklar' => [
                'seciliOzellikler' => $this->seciliOzellikler($pdo, $rs),
                'oneCikanOzellikler' => $this->oneCikanOzellikler($pdo, $rs),
                'oneCikanEtiketler' => $this->selectedRibbonLabels($rs),
                'evKurallari' => $this->evKurallari($pdo, $rs),
                'dahilHizmetler' => $this->dahilHizmetler($pdo, $rs),
                'havuzlar' => $this->havuzlar($pdo, $id),
                'odalar' => $this->odalar($pdo, $id),
            ],
            'fiyatlandirmaVeKurallar' => [
                'donemselFiyatlandirma' => $this->donemselFiyatlandirma($pdo, $id, $siteId),
                'para_birimi' => $this->currencyCode($rs['doviz'] ?? ''),
                'currency' => $this->currencies($pdo),
                'sabitEkstraUcretler' => $this->sabitEkstraUcretler($rawRs, $siteId),
                'odemeAyarlari' => [
                    'depozito' => [
                        'tip' => 'percentage',
                        'tutar' => 0,
                        'oran' => (float) $this->firstValueFrom($rs, ['depozito']),
                    ],
                    'komisyonOrani' => (float) $this->firstValueFrom($rs, ['kazancorani']),
                    'izinVerilenOnOdemeYontemi' => $this->izinVerilenOnOdemeYontemi($pdo, (int) ($rs['FirstPaymentTypeId'] ?? 0)),
                    'paymentType' => $this->paymentType($rs['paymentType'] ?? ''),
                    'odemeTipi' => $this->selectedPaymentType($rs['paymentType'] ?? ''),
                ],
                'ekstraUcretler' => $this->ekstraUcretler($pdo, $id),
                'indirimler' => $this->indirimler($pdo, $id, $siteId),
            ],
            'konumBilgileri' => [
                'emlak_bolgesi' => (int) ($rs['emlak_bolgesi'] ?? 0),
                'emlak_bolgesi_baslik' => $this->firstValueFrom($rs, ['emlak_bolgesi_baslik']),
                'n_emlak_bolgesi' => (int) ($rs['n_emlak_bolgesi'] ?? 0),
                'n_emlak_bolgesi_baslik' => $this->firstValueFrom($rs, ['n_emlak_bolgesi_baslik']),
                'il' => $konum['il'],
                'ilce' => $konum['ilce'],
                'mahalle_id' => (int) ($rs['emlak_bolgesi'] ?? 0),
                'mahalle' => $konum['mahalle'],
                'n_il' => $nKonum['il'],
                'n_ilce' => $nKonum['ilce'],
                'n_mahalle_id' => (int) ($rs['n_emlak_bolgesi'] ?? 0),
                'n_mahalle' => $nKonum['mahalle'],
                'enlem' => $this->firstValueFrom($rs, ['enlem']),
                'boylam' => $this->firstValueFrom($rs, ['boylam']),
                'konumNotlari' => $this->konumNotlari($pdo, $rawRs),
                // Istekteki sitenin konum notu (homes.konum_not + site soneki); yeni ekranin Konum Notu alani.
                'konumNotu' => $this->firstValueFrom($rawRs, ['konum_not' . $this->configuredSiteSuffix($siteId)]),
                'mesafeler' => $this->mesafeler($mesafelerValues),
                'mesafeHesaplamaTipi' => $this->firstValueFrom($rs, ['mesafe_cetvelitipi']),
            ],
            // Site-ozel ek alanlarin degerleri (config homes_extra_fields): [anahtar => deger].
            'ekAlanlar' => (object) array_merge(
                HomesExtraFields::values($this->app, $rawRs, HomesExtraFields::siteSuffix($this->app, $siteId)),
                HomesExtraFields::relationValues($pdo, $this->app, $id)
            ),
            'medyaBilgileri' => [
                'resimler' => $this->resimler($images, $rs),
                'videolar' => $this->filledValues($rs, ['video']),
                // Birden fazla kapak secilebilir mi (config homes_two_cover_images; kapaliysa tek kapak).
                'cokluKapak' => !empty($this->app['homes_two_cover_images']),
            ],
            'seoBilgileri' => [
                'metaBaslik' => $this->firstValueFrom($rs, ['title']),
                'metaAnahtarKelimeler' => $this->firstValueFrom($rs, ['keywords']),
                'metaAciklama' => $this->firstValueFrom($rs, ['description']),
                'slug' => $this->firstValueFrom($rs, ['url']),
                'canonical' => $this->firstValueFrom($rs, ['canonical']),
            ],
        ]);
    }

    /**
     * @param array<string,mixed> $params
     * @return array<string,mixed>|false
     */
    private function fetchOne(PDO $pdo, string $sql, array $params = [])
    {
        $stmt = $this->execute($pdo, $sql, $params);

        return $stmt->fetch(PDO::FETCH_ASSOC);
    }

    /**
     * @param array<string,mixed> $params
     * @return array<int,array<string,mixed>>
     */
    private function fetchAll(PDO $pdo, string $sql, array $params = []): array
    {
        $stmt = $this->execute($pdo, $sql, $params);

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * @param array<string,mixed> $params
     */
    private function execute(PDO $pdo, string $sql, array $params = []): \PDOStatement
    {
        $stmt = $pdo->prepare($sql);
        foreach ($params as $key => $value) {
            $stmt->bindValue($key, $value, is_int($value) ? PDO::PARAM_INT : PDO::PARAM_STR);
        }
        $stmt->execute();

        return $stmt;
    }

    /**
     * @param array<int,array<string,mixed>> $sites
     * @return array<int,array<string,mixed>>
     */
    private function fetchSayfalar(PDO $pdo, array $sites): array
    {
        $rows = [];
        foreach ($sites as $site) {
            $suffix = $this->safeDbTableSuffix((string) ($site['dbtable'] ?? ''));
            $siteId = (int) ($site['id'] ?? 0);
            $rows[$siteId] = $this->fetchAll(
                $pdo,
                "SELECT *
                 FROM sayfalar{$suffix}
                 WHERE aktif = 1 AND id = 24
                 ORDER BY siralama ASC"
            );
        }

        return $rows;
    }

    /**
     * @param array<int,array<string,mixed>> $parents
     * @return array<int,array<int,array<string,mixed>>>
     */
    private function fetchTipKategori(PDO $pdo, array $parents, array $rs): array
    {
        $selectedIds = $this->selectedIdMap((string) ($rs['kategori'] ?? ''), ',');
        $emlakTipi = (int) ($rs['emlak_tipi'] ?? 0);
        if ($emlakTipi > 0) {
            $selectedIds[$emlakTipi] = true;
        }

        $rows = [];
        foreach ($parents as $parent) {
            $cat = (int) ($parent['id'] ?? 0);
            if ($cat <= 0) {
                continue;
            }

            $children = $this->fetchAll(
                $pdo,
                'SELECT id, baslik FROM tip WHERE cat = :cat AND aktif = 1 ORDER BY siralama ASC',
                [':cat' => $cat]
            );
            $rows[$cat] = array_map(function (array $row) use ($selectedIds): array {
                $id = (int) ($row['id'] ?? 0);

                return [
                    'id' => $id,
                    'baslik' => $row['baslik'] ?? '',
                    'selected' => isset($selectedIds[$id]),
                ];
            }, $children);
        }

        return $rows;
    }

    /**
     * @param array<int,array<string,mixed>> $rows
     * @return array<int,array{baslik:mixed}>
     */
    private function onlyBaslik(array $rows): array
    {
        return array_map(
            static function (array $row): array {
                return [
                    'baslik' => trim((string) ($row['baslik'] ?? '')) !== ''
                        ? $row['baslik']
                        : ''
                ];
            },
            $rows
        );
    }

    /**
     * @param array<string,mixed> $rs
     * @return array<int,string>
     */
    private function selectedRibbonLabels(array $rs): array
    {
        return $this->filledValues($rs, ['ribbon1', 'ribbon', 'ribbon2']);
    }

    /**
     * @param array<string,mixed> $rs
     * @return array<int,array<string,mixed>>
     */
    private function seciliOzellikler(PDO $pdo, array $rs): array
    {
        $selectedIds = $this->selectedIdMap((string) ($rs['ozellikler'] ?? ''), '#');
        $rows = $this->fetchAll(
            $pdo,
            "SELECT ozellikler.*
             FROM ozellikler
             ORDER BY cat ASC, siralama ASC"
        );

        $features = [];
        foreach ($rows as $row) {
            $id = (int) ($row['id'] ?? 0);
            if ($id <= 0) {
                continue;
            }

            $features[] = [
                'id' => $id,
                'cat' => (int) ($row['cat'] ?? 0),
                'baslik' => $row['baslik'] ?? '',
                'selected' => isset($selectedIds[$id]),
            ];
        }

        return $this->buildOzellikTree($features);
    }

    /**
     * @param array<int,array<string,mixed>> $rows
     * @return array<int,array<string,mixed>>
     */
    private function buildOzellikTree(array $rows): array
    {
        $items = [];
        foreach ($rows as $row) {
            $id = (int) ($row['id'] ?? 0);
            if ($id <= 0) {
                continue;
            }

            $row['children'] = [];
            $items[$id] = $row;
        }

        $tree = [];
        foreach ($items as $id => &$item) {
            $parentId = (int) ($item['cat'] ?? 0);
            if ($parentId > 0 && isset($items[$parentId])) {
                $items[$parentId]['children'][] = &$item;
                continue;
            }

            $tree[] = &$item;
        }
        unset($item);

        return $tree;
    }

    /**
     * @param array<string,mixed> $rs
     * @return array<int,array<string,mixed>>
     */
    private function oneCikanOzellikler(PDO $pdo, array $rs): array
    {
        $selectedIds = $this->selectedIdMap((string) ($rs['onecikan'] ?? ''), ',');
        // Tablo yoksa (setup calismamis) bos: ilan detayinda bolum gizlenir.
        if ((int) $pdo->query("SELECT CASE WHEN OBJECT_ID(N'dbo.oneCikanOzellikler', N'U') IS NULL THEN 0 ELSE 1 END")->fetchColumn() !== 1) {
            return [];
        }
        $hasSort = (int) $pdo->query("SELECT CASE WHEN COL_LENGTH('dbo.oneCikanOzellikler', 'siralama') IS NULL THEN 0 ELSE 1 END")->fetchColumn() === 1;
        $hasActive = (int) $pdo->query("SELECT CASE WHEN COL_LENGTH('dbo.oneCikanOzellikler', 'aktif') IS NULL THEN 0 ELSE 1 END")->fetchColumn() === 1;
        $rows = $this->fetchAll(
            $pdo,
            'SELECT id, baslik, ' . ($hasActive ? 'CAST(ISNULL(aktif, 1) AS int)' : 'CAST(1 AS int)') . ' AS aktif
             FROM oneCikanOzellikler
             ORDER BY ' . ($hasSort ? 'ISNULL(siralama, 2147483647) ASC, ' : '') . 'baslik ASC'
        );

        $items = [];
        foreach ($rows as $row) {
            $id = (int) ($row['id'] ?? 0);
            if ($id <= 0) {
                continue;
            }
            // Pasifler de listelenir (panelde "pasif" etiketiyle); aktif bilgisi ayrica doner.
            $items[] = [
                'id' => $id,
                'baslik' => $row['baslik'] ?? '',
                'selected' => isset($selectedIds[$id]),
                'aktif' => (int) ($row['aktif'] ?? 1) === 1,
            ];
        }

        return $items;
    }

    /**
     * @param array<string,mixed> $rs
     * @return array<int,array<string,mixed>>
     */
    private function evKurallari(PDO $pdo, array $rs): array
    {
        $selectedIds = $this->selectedIdMap((string) ($rs['kurallar'] ?? ''), ',');
        $rows = $this->fetchAll(
            $pdo,
            'SELECT id, baslik FROM kurallar ORDER BY baslik ASC'
        );

        return $this->checkboxItems($rows, $selectedIds);
    }

    /**
     * @param array<string,mixed> $rs
     * @return array<int,array<string,mixed>>
     */
    private function dahilHizmetler(PDO $pdo, array $rs): array
    {
        $selectedIds = $this->selectedIdMap((string) ($rs['fiyata_dahil'] ?? ''), '#');
        $rows = $this->fetchAll(
            $pdo,
            'SELECT id, baslik FROM dahilOlanlar ORDER BY siralama ASC'
        );

        return $this->checkboxItems($rows, $selectedIds);
    }

    /**
     * @param array<int,array<string,mixed>> $rows
     * @param array<int,bool> $selectedIds
     * @return array<int,array<string,mixed>>
     */
    private function checkboxItems(array $rows, array $selectedIds): array
    {
        $items = [];
        foreach ($rows as $row) {
            $id = (int) ($row['id'] ?? 0);
            if ($id <= 0) {
                continue;
            }

            $items[] = [
                'id' => $id,
                'baslik' => $row['baslik'] ?? '',
                'selected' => isset($selectedIds[$id]),
            ];
        }

        return $items;
    }

    /**
     * @return array<string,mixed>
     */
    private function izinVerilenOnOdemeYontemi(PDO $pdo, int $firstPaymentTypeId): array
    {
        if ($firstPaymentTypeId <= 0) {
            return [];
        }

        $row = $this->fetchOne(
            $pdo,
            'SELECT Id, Title FROM Finance.FirstPaymentTypes WHERE Id = :id',
            [':id' => $firstPaymentTypeId]
        );
        if (!is_array($row)) {
            return [];
        }

        return [
            'id' => (int) ($row['Id'] ?? 0),
            'title' => (string) ($row['Title'] ?? ''),
        ];
    }

    /**
     * @param array<string,mixed> $rs
     * @return array<string,mixed>
     */
    private function selectedBakimci(PDO $pdo, array $rs): array
    {
        $homeId = (int) ($rs['id'] ?? 0);
        $name = trim($this->firstValueFrom($rs, ['bakimciad']));
        $phone = trim($this->firstValueFrom($rs, ['bakimcitel']));
        if ($homeId <= 0 && $name === '' && $phone === '') {
            return [];
        }

        try {
            if (!$this->tableExists($pdo, 'dbo', 'bakimcilar')) {
                return [];
            }

            $row = $this->fetchOne(
                $pdo,
                "SELECT TOP 1
                        id,
                        bakimciAdi AS title,
                        bakimciAdi AS name,
                        bakimcitel AS phone,
                        bakimciEmail AS email,
                        bakimciAdres AS address,
                        homesId AS homes_id
                 FROM dbo.bakimcilar
                 WHERE (:home_id > 0 AND homesId = :home_id_match)
                    OR (:phone <> '' AND bakimcitel = :phone_match)
                    OR (:name <> '' AND bakimciAdi = :name_match)
                 ORDER BY
                    CASE WHEN homesId = :home_id_order THEN 0 ELSE 1 END,
                    CASE WHEN bakimcitel = :phone_order THEN 0 ELSE 1 END,
                    id ASC",
                [
                    ':home_id' => $homeId,
                    ':home_id_match' => $homeId,
                    ':home_id_order' => $homeId,
                    ':phone' => $phone,
                    ':phone_match' => $phone,
                    ':name' => $name,
                    ':name_match' => $name,
                    ':phone_order' => $phone,
                ]
            );
        } catch (\PDOException $e) {
            return [];
        }

        if (!is_array($row)) {
            return [];
        }

        return [
            'id' => (int) ($row['id'] ?? 0),
            'title' => (string) ($row['title'] ?? ''),
            'name' => (string) ($row['name'] ?? ''),
            'phone' => (string) ($row['phone'] ?? ''),
            'email' => (string) ($row['email'] ?? ''),
            'address' => (string) ($row['address'] ?? ''),
            'homes_id' => (int) ($row['homes_id'] ?? 0),
        ];
    }

    /**
     * @return array<string,mixed>
     */
    private function donemselFiyatlandirma(PDO $pdo, int $homeId, int $siteId): array
    {
        $calendarHome = $this->fetchOne(
            $pdo,
            'SELECT * FROM KiralamaTakvimi.CalendarHomes WHERE homesId = :homeId',
            [':homeId' => $homeId]
        );
        if (!is_array($calendarHome)) {
            $calendarHome = [];
        }

        // sezonlar tarihleri iki bicimde olabilir (gg.aa.yyyy, yyyy-aa-gg).
        $anyTarih1 = \App\Support\SqlDate::any('tarih1');
        $anyTarih2 = \App\Support\SqlDate::any('tarih2');

        $years = $this->fetchAll(
            $pdo,
            "SELECT YEAR({$anyTarih2}) AS yeardate
             FROM sezonlar
             WHERE LEN(tarih2) >= 10
               AND {$anyTarih2} IS NOT NULL
               AND site = :site
               AND islem = 'emlak'
               AND islem_id = :homeId
             GROUP BY YEAR({$anyTarih2})
             ORDER BY YEAR({$anyTarih2}) DESC",
            [
                ':site' => $siteId,
                ':homeId' => $homeId,
            ]
        );
        $selectedYear = isset($years[0]['yeardate']) ? (int) $years[0]['yeardate'] : 0;

        $siteSuffix = $this->siteDbTableSuffix($pdo, $siteId);
        // Temizlik / hasar ucretinin dovizi: homes.ekstra_doviz{site soneki}, yoksa homes.ekstra_doviz (kolon yoksa bos)
        $extraCurrencySelect = "'' AS ekstra_doviz";
        foreach (array_unique(['ekstra_doviz' . $siteSuffix, 'ekstra_doviz']) as $extraCurrencyColumn) {
            if ($this->columnExists($pdo, 'dbo', 'homes', $extraCurrencyColumn)) {
                $extraCurrencySelect = "[{$extraCurrencyColumn}] AS ekstra_doviz";
                break;
            }
        }
        $villa = $this->fetchOne(
            $pdo,
            "SELECT doviz{$siteSuffix} AS doviz, hasar{$siteSuffix} AS hasar, {$extraCurrencySelect}
             FROM homes
             WHERE id = :homeId",
            [':homeId' => $homeId]
        );
        if (!is_array($villa)) {
            $villa = [];
        }

        $rows = $this->fetchAll(
            $pdo,
            "SELECT *,
                    YEAR({$anyTarih2}) AS yeardate
             FROM sezonlar
             WHERE site = :site
               AND islem = 'emlak'
               AND islem_id = :homeId
             ORDER BY {$anyTarih1} ASC",
            [
                ':site' => $siteId,
                ':homeId' => $homeId,
            ]
        );

        // Sezon isitma alanlari: config homes_season_heating / homes_season_heating_off acik VE kolon varsa
        // (kolon bazi sitelerde kullanilmadan duruyor; varsayilan kapali).
        $hasHeating = !\App\Support\HeatingExtra::enabled() && !empty($this->app['homes_season_heating'])
            && $this->columnExists($pdo, 'dbo', 'sezonlar', 'isitmaFiyat');
        $hasHeatingOff = !\App\Support\HeatingExtra::enabled() && !empty($this->app['homes_season_heating_off'])
            && $this->columnExists($pdo, 'dbo', 'sezonlar', 'isitmaHizmetDisi');
        $weekendPrices = \App\Support\HomesPriceTable::weekendEnabled($pdo, $this->app);

        $sezonlar = [];
        foreach ($rows as $row) {
            $fiyat = $this->firstNonEmptyValue($row, ['fiyat']);
            $year = (int) ($row['yeardate'] ?? 0);
            $sezonlar[] = [
                'id' => (int) ($row['id'] ?? 0),
                'year' => $year,
                'visible' => $selectedYear === 0 || $year === $selectedYear,
                'sezon' => $this->firstNonEmptyValue($row, ['sezon']),
                'tarih1' => $this->firstNonEmptyValue($row, ['tarih1']),
                'tarih2' => $this->firstNonEmptyValue($row, ['tarih2']),
                'fiyat' => $fiyat,
                'fiyat_tipi' => 'haftalik',
                'gecelik_fiyat' => is_numeric($fiyat) ? ((float) $fiyat / 7) : '',
                'haftalik_fiyat' => $fiyat,
                'min_gece' => $this->firstNonEmptyValue($row, ['gece']),
                'minKonaklama' => $this->firstNonEmptyValue($row, ['gece']),
                'temizlik_gece' => $this->firstNonEmptyValue($row, ['temizlikGece']),
                'temizlik_fiyat' => $this->firstNonEmptyValue($row, ['temizlikFiyat']),
                // Isitma (kolon sitede yoksa null): fiyat ve pasif (hizmet disi) 0/1
                'isitma_fiyat' => $hasHeating ? $this->firstNonEmptyValue($row, ['isitmaFiyat']) : null,
                'isitma_hizmet_disi' => $hasHeatingOff ? (in_array(strtolower(trim((string) ($row['isitmaHizmetDisi'] ?? ''))), ['1', 'true'], true) ? 1 : 0) : null,
            ];
        }

        $calendarLinked = $calendarHome !== [];

        return [
            'site_id' => $siteId,
            'calendar_url' => 'calendar.asp?islem_id=' . $homeId . '&site=' . $siteId,
            'calendar_linked' => $calendarLinked,
            'price_transfer_warning' => $calendarLinked,
            'years' => array_map(static function (array $row): int {
                return (int) ($row['yeardate'] ?? 0);
            }, $years),
            'selected_year' => $selectedYear,
            'currency' => $this->currencyCode($villa['doviz'] ?? ''),
            'damage_deposit' => $this->firstNonEmptyValue($villa, ['hasar']),
            // Temizlik ve hasar depozitosunun ortak dovizi; bos ise panel villanin dovizini (currency) kullanir
            'extra_currency' => $this->currencyCode($villa['ekstra_doviz'] ?? ''),
            'fiyat_tipleri' => [
                ['id' => 'gunluk', 'title' => 'Gunluk'],
                ['id' => 'haftalik', 'title' => 'Haftalik'],
            ],
            'calendar_settings' => $calendarLinked ? $this->calendarSettings($calendarHome) : [],
            // Hafta sonu fiyatlari: config homes_weekend_prices acik ve dbo.haftasonu varsa; degilse bolum gorunmez
            'haftasonu_var' => $weekendPrices,
            'haftasonu' => $weekendPrices ? \App\Support\HomesPriceTable::weekendRowsForHome($pdo, $homeId, $siteId) : [],
            'sezon_isitma' => $hasHeating,
            'sezon_isitma_hizmet_disi' => $hasHeatingOff,
            'sezonlar' => $sezonlar,
        ];
    }

    /**
     * @param array<string,mixed> $calendarHome
     * @return array<string,mixed>
     */
    private function calendarSettings(array $calendarHome): array
    {
        return [
            'homesId' => (int) ($calendarHome['homesId'] ?? 0),
            'estateId' => (int) ($calendarHome['EstateId'] ?? 0),
            'roomType' => (string) ($calendarHome['RoomType'] ?? ''),
            'connectionType' => (string) ($calendarHome['ConnectionType'] ?? ''),
            'hotelRunnerAddCommission' => (bool) ($calendarHome['HotelRunnerAddCommission'] ?? false),
            'hotelRunnerAutoPriceImport' => (bool) ($calendarHome['HotelRunnerAutoPriceImport'] ?? false),
            'autoPriceImport' => (bool) ($calendarHome['AutoPriceImport'] ?? false),
            'autoPriceImportColumnLastUpdate' => $this->firstNonEmptyValue($calendarHome, ['AutoPriceImportColumnLastUpdate']),
            'autoDiscountImport' => (bool) ($calendarHome['AutoDiscountImport'] ?? false),
            'autoDiscountImportColumnLastUpdate' => $this->firstNonEmptyValue($calendarHome, ['AutoDiscountImportColumnLastUpdate']),
            'lastPriceCallback' => $this->firstNonEmptyValue($calendarHome, ['LastPriceCallback']),
            'lastPriceUpdated' => $this->firstNonEmptyValue($calendarHome, ['LastPriceUpdated']),
        ];
    }

    private function siteDbTableSuffix(PDO $pdo, int $siteId): string
    {
        foreach ($this->fetchSites($pdo) as $site) {
            if ((int) ($site['id'] ?? 0) === $siteId) {
                return $this->safeDbTableSuffix((string) ($site['dbtable'] ?? ''));
            }
        }

        return '';
    }

    /**
     * @param array<string,mixed> $home
     * @return array<string,string>
     */
    private function sabitEkstraUcretler(array $home, int $siteId): array
    {
        $suffix = $this->configuredSiteSuffix($siteId);

        return [
            'hasarDepozitosu' => $this->firstNonEmptyValue($home, ['hasar' . $suffix, 'hasar']),
            'temizlik' => $this->firstNonEmptyValue($home, ['temizlik' . $suffix, 'temizlik']),
            'elektrikSu' => $this->firstNonEmptyValue($home, ['elektrik' . $suffix, 'elektrik']),
        ];
    }

    private function configuredSiteSuffix(int $siteId): string
    {
        $suffixes = $this->app['site_column_suffixes'] ?? [];
        $suffix = is_array($suffixes) && array_key_exists($siteId, $suffixes)
            ? (string) $suffixes[$siteId]
            : '';

        return $this->safeDbTableSuffix($suffix);
    }

    /**
     * @return array<int,array<string,mixed>>
     */
    private function ekstraUcretler(PDO $pdo, int $homeId): array
    {
        if (!$this->tableExists($pdo, 'dbo', 'HomesExtraPaymentPrices')) {
            return [];
        }

        $legacyIdSelect = '';
        $legacyIdJoin = '';
        if ($this->tableExists($pdo, 'dbo', 'HomesExtraPayments')) {
            $legacyIdSelect = ', legacy_ep.id AS legacy_extra_payment_id, legacy_ep.IsOptional AS legacy_is_optional';
            $legacyIdJoin = "
             OUTER APPLY (
                 SELECT TOP 1 lep.id, lep.IsOptional
                 FROM dbo.HomesExtraPayments lep
                 WHERE lep.homesId = ep.HomesId
                   AND lep.title = COALESCE(NULLIF(ep.Description, N''), ept.Name, ept.Code)
                   AND CONVERT(varchar(10), lep.start_date, 104) = CONVERT(varchar(10), ep.StartDate, 104)
                   AND CONVERT(varchar(10), lep.end_date, 104) = CONVERT(varchar(10), ep.EndDate, 104)
                 ORDER BY lep.id ASC
             ) legacy_ep";
        }

        $rows = $this->fetchAll(
            $pdo,
            "SELECT ep.*,
                    ept.Code AS type_code,
                    ept.Name AS type_name,
                    ept.HomeColumnBase AS home_column_base,
                    CONVERT(varchar(10), ep.StartDate, 103) AS start_date_formatted,
                    CONVERT(varchar(10), ep.EndDate, 103) AS end_date_formatted
                    {$legacyIdSelect}
             FROM dbo.HomesExtraPaymentPrices ep
             INNER JOIN dbo.HomesExtraPaymentTypes ept ON ept.ExtraPaymentTypeId = ep.ExtraPaymentTypeId
             {$legacyIdJoin}
             WHERE ep.HomesId = :homeId
               AND ep.IsDeleted = 0
               AND ept.IsDeleted = 0
             ORDER BY ep.StartDate ASC, ep.ExtraPaymentPriceId ASC",
            [':homeId' => $homeId]
        );

        $items = [];
        foreach ($rows as $row) {
            $extraPaymentPriceId = (int) ($row['ExtraPaymentPriceId'] ?? 0);
            $extraPaymentId = (int) ($row['legacy_extra_payment_id'] ?? 0);
            // IsOptional: 0 zorunlu, 1 opsiyonel. Eski kayit yoksa opsiyonel sayilir (hesaba zaten girmez).
            $isOptional = (int) ($row['legacy_is_optional'] ?? 1);
            $items[] = [
                'extraPaymentPriceId' => $extraPaymentPriceId,
                'extraPaymentId' => $extraPaymentId,
                'durum' => $isOptional === 0 ? 'zorunlu' : 'opsiyonel',
                'season_id' => (int) ($row['SeasonId'] ?? 0),
                'start_date' => $this->firstNonEmptyValue($row, ['start_date_formatted', 'StartDate']),
                'end_date' => $this->firstNonEmptyValue($row, ['end_date_formatted', 'EndDate']),
                'type_id' => (int) ($row['ExtraPaymentTypeId'] ?? 0),
                'type_code' => $this->firstNonEmptyValue($row, ['type_code']),
                'title' => $this->firstNonEmptyValue($row, ['type_name']),
                'home_column_base' => \App\Support\HeatingExtra::enabled()
                    && \App\Support\HeatingExtra::isType((string) ($row['type_code'] ?? ''), (string) ($row['home_column_base'] ?? ''))
                    ? '' : $this->firstNonEmptyValue($row, ['home_column_base']),
                'currency_id' => (int) ($row['CurrencyId'] ?? 0),
                'fiyat_tipi' => $this->firstNonEmptyValue($row, ['PriceType']),
                'amount' => $this->firstNonEmptyValue($row, ['Value']),
                'description' => $this->firstNonEmptyValue($row, ['Description', 'type_name']),
            ];
        }

        return $items;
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

    /**
     * Emlagin bakanlik belge bilgileri (kanun7464). Kayit yoksa alanlar bos doner.
     *
     * @return array<string,mixed>
     */
    private function belgeBilgileri(PDO $pdo, int $homeId): array
    {
        $row = [];
        if ($this->columnExists($pdo, 'dbo', 'kanun7464', 'homeId')) {
            $found = $this->fetchOne($pdo, 'SELECT TOP 1 * FROM kanun7464 WHERE homeId = :id', [':id' => $homeId]);
            if (is_array($found)) {
                // Kolon adlari eski panelde karisik harfli; buyuk/kucuk harf duyarsiz okunur
                $row = array_change_key_case($found, CASE_LOWER);
            }
        }

        // Config homes_belge_no_homes: kanun7464'te belge no yoksa eski panelin yazdigi homes.gavelBelgeNo gosterilir
        if (!empty($this->app['homes_belge_no_homes']) && trim((string) ($row['gavelbelgeno'] ?? '')) === ''
            && $this->columnExists($pdo, 'dbo', 'homes', 'gavelBelgeNo')
        ) {
            $home = $this->fetchOne($pdo, 'SELECT gavelBelgeNo FROM homes WHERE id = :id', [':id' => $homeId]);
            $homeBelgeNo = is_array($home) ? trim((string) ($home['gavelBelgeNo'] ?? '')) : '';
            if ($homeBelgeNo !== '') {
                $row['gavelbelgeno'] = $homeBelgeNo;
            }
        }

        return [
            'gavel_belge_no' => $this->firstValueFrom($row, ['gavelbelgeno']),
            'gavel_belge_tipi' => $this->firstValueFrom($row, ['gavelbelgetipi']),
            'belge_suresi_tipi' => $this->belgeSuresiTipi($row),
            'belge_sahibi_unvani' => $this->firstValueFrom($row, ['belgesahibiunvani']),
            'belge_json' => $this->firstValueFrom($row, ['gavelbelgedata']),
            // Tabloda kayitli sorgu alanlari (toplu guncelleme bunlari doldurur); detayda sonuc olarak gosterilir
            'sonuc' => [
                'BelgeNo' => $this->firstValueFrom($row, ['gavelbelgeno']),
                'BelgeSahip' => $this->firstValueFrom($row, ['gavelbelgesahip']),
                'Il' => $this->firstValueFrom($row, ['gavelil']),
                'Ilce' => $this->firstValueFrom($row, ['gavelilce']),
                'BelgeKonutTip' => $this->firstValueFrom($row, ['gavelbelgekonuttip']),
                'Adres' => $this->firstValueFrom($row, ['gaveladres']),
                'KonutAdet' => $this->firstValueFrom($row, ['gavelkonutadet']),
                'OdaSayi' => $this->firstValueFrom($row, ['gavelodasayi']),
                'YatakSayi' => $this->firstValueFrom($row, ['gavelyataksayi']),
            ],
        ];
    }

    /**
     * Sure tipi ayardaki kolondan (gavel_duration_column) okunur; API degeri 1 suresiz, 2 sureli.
     * 0/1 tutan kolonda (GavelBelgeSureli) bos deger suresiz sayilir.
     *
     * @param array<string,mixed> $row Kucuk harfli kolon adlari
     */
    private function belgeSuresiTipi(array $row): string
    {
        $column = strtolower($this->gavelDurationColumn());
        if (!$this->gavelDurationIsZeroBased()) {
            return $this->firstValueFrom($row, [$column]);
        }
        if ($row === []) {
            return '';
        }

        return trim((string) ($row[$column] ?? '')) === '1' ? '2' : '1';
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
     * @return array<int,array<string,mixed>>
     */
    private function indirimler(PDO $pdo, int $homeId, int $siteId): array
    {
        $rows = $this->fetchAll(
            $pdo,
            "SELECT *,
                    REPLACE(CONVERT(varchar, showdate1, 104), '.', '/') AS showdate1_formatted,
                    REPLACE(CONVERT(varchar, showdate2, 104), '.', '/') AS showdate2_formatted,
                    REPLACE(CONVERT(varchar, tarih1, 104), '.', '/') AS tarih1_formatted,
                    REPLACE(CONVERT(varchar, tarih2, 104), '.', '/') AS tarih2_formatted
             FROM indirimler
             WHERE site = :site
               AND emlak = :homeId
             ORDER BY CONVERT(date, tarih1, 104) ASC",
            [
                ':site' => $siteId,
                ':homeId' => $homeId,
            ]
        );

        $items = [];
        foreach ($rows as $row) {
            $items[] = [
                'id' => (int) ($row['id'] ?? 0),
                'tarih1' => $this->firstNonEmptyValue($row, ['tarih1_formatted', 'tarih1']),
                'tarih2' => $this->firstNonEmptyValue($row, ['tarih2_formatted', 'tarih2']),
                'showdate1' => $this->firstNonEmptyValue($row, ['showdate1_formatted', 'showdate1']),
                'showdate2' => $this->firstNonEmptyValue($row, ['showdate2_formatted', 'showdate2']),
                'oran' => $this->firstNonEmptyValue($row, ['oran']),
                'sahte_oran' => $this->firstNonEmptyValue($row, ['sahte_oran']),
                // Siteye gore tur (config homes_discount_types); listede olmayan / NULL kayitlar varsayilan sayilir.
                'discountType' => HomesDiscountTypes::normalize($row['discountType'] ?? null, $this->app),
            ];
        }

        return $items;
    }

    /**
     * @return array<int,array<string,mixed>>
     */
    private function havuzlar(PDO $pdo, int $homeId): array
    {
        $isitmaSelect = $this->columnExists($pdo, 'dbo', 'havuztanimlamari', 'isitma')
            ? 'ht.isitma'
            : 'CAST(NULL AS bit) AS isitma';
        $rows = $this->fetchAll(
            $pdo,
            "SELECT
                ht.id,
                ht.homesId,
                ht.tipId,
                htip.baslik AS tipBaslik,
                ht.deger,
                ht.havuzTipiId,
                hvt.baslik AS havuzTipiBaslik,
                ht.uzunluk,
                ht.genislik,
                ht.derinlik,
                ht.tamKorunakli,
                {$isitmaSelect}
             FROM dbo.havuztanimlamari ht
             INNER JOIN dbo.havuztipitanimlari htip ON htip.id = ht.tipId
             LEFT JOIN dbo.havuz_tipi hvt ON hvt.id = ht.havuzTipiId
             WHERE ht.homesId = :homeId
             ORDER BY ht.tipId ASC",
            [':homeId' => $homeId]
        );

        $pools = [];
        foreach ($rows as $row) {
            $deger = $this->firstNonEmptyValue($row, ['deger']);
            if ($deger === '') {
                continue;
            }

            $pools[] = [
                'id' => (int) ($row['id'] ?? 0),
                'homesId' => (int) ($row['homesId'] ?? 0),
                'tipId' => (int) ($row['tipId'] ?? 0),
                'tip' => $this->firstNonEmptyValue($row, ['tipBaslik']),
                'deger' => $deger,
                'havuzTipi' => $this->firstNonEmptyValue($row, ['havuzTipiBaslik']),
                'uzunluk' => $this->firstNonEmptyValue($row, ['uzunluk']),
                'genislik' => $this->firstNonEmptyValue($row, ['genislik']),
                'derinlik' => $this->firstNonEmptyValue($row, ['derinlik']),
                'tamKorunakli' => $this->firstNonEmptyValue($row, ['tamKorunakli']),
                'isitma' => isset($row['isitma']) && $row['isitma'] !== null ? (int) $row['isitma'] : 0,
            ];
        }

        return $pools;
    }

    /**
     * @return array<int,array<string,mixed>>
     */
    private function odalar(PDO $pdo, int $id): array
    {
        $yatakTipleri = $this->fetchAll(
            $pdo,
            'SELECT id, baslik, degerturu, degerleri, yatakmi FROM yatak_tipleri ORDER BY yatakmi ASC'
        );
        $rows = $this->fetchAll(
            $pdo,
            "SELECT DISTINCT
                ov.i,
                ov.odalarId,
                ISNULL(o.baslik, '') AS tip,
                deg = STUFF((
                    SELECT '=', CONVERT(varchar, yatak_tipleriId) + ';/' + ISNULL(deger, '')
                    FROM odalarValues
                    WHERE odalarId = ov.odalarId AND homesId = :idInner AND i = ov.i
                    FOR XML PATH('')
                ), 1, 1, '')
             FROM odalarValues ov
             LEFT JOIN odalar o ON o.id = ov.odalarId
             WHERE ov.homesId = :idOuter",
            [
                ':idInner' => $id,
                ':idOuter' => $id,
            ]
        );

        $satirlar = [];
        $say = 0;
        foreach ($rows as $row) {
            $say++;
            $values = $this->parseYatakDegerleri((string) ($row['deg'] ?? ''));
            $yataklar = [];
            foreach ($yatakTipleri as $yatakTipi) {
                $yatakId = (int) ($yatakTipi['id'] ?? 0);
                if ($yatakId <= 0) {
                    continue;
                }

                $deger = $values[$yatakId] ?? '';
                if (trim((string) $deger) === '') {
                    continue;
                }

                $yataklar[] = [
                    'id' => $yatakId,
                    'name' => $yatakTipi['baslik'] ?? '',
                    'value' => $deger,
                ];
            }

            $satirlar[] = [
                'sira' => $say,
                'i' => (int) ($row['i'] ?? 0),
                'odalarId' => (int) ($row['odalarId'] ?? 0),
                'odaAdi' => $row['tip'] ?? '',
                'select_name' => 'odalar_y_' . $say,
                'yataklar' => $yataklar,
            ];
        }

        return $satirlar;
    }

    /**
     * @return array<int,string>
     */
    private function parseYatakDegerleri(string $deg): array
    {
        $values = [];
        foreach (explode('=', $deg) as $part) {
            $part = trim($part);
            if ($part === '') {
                continue;
            }

            $pieces = explode(';/', $part, 2);
            if (count($pieces) !== 2 || !is_numeric(trim($pieces[0]))) {
                continue;
            }

            if (trim((string) $pieces[1]) === '') {
                continue;
            }

            $values[(int) trim($pieces[0])] = (string) $pieces[1];
        }

        return $values;
    }

    /**
     * @param array<int,array<string,mixed>> $rows
     * @return array<int,array<string,mixed>>
     */
    private function mesafeler(array $rows): array
    {
        return array_map(function (array $row): array {
            return [
                'id' => (int) ($row['id'] ?? 0),
                'mesafeler_id' => (int) ($row['mesafelerId'] ?? 0),
                'Baslik' => $this->firstValueFrom($row, ['Baslik']),
                'Aciklama' => $this->firstValueFrom($row, ['Aciklama']),
                'Mesafe' => $this->firstValueFrom($row, ['Mesafe']),
                'tip' => $this->firstValueFrom($row, ['Baslik']),
                'mesafe' => $this->firstValueFrom($row, ['Mesafe']),
                'aciklama' => $this->firstValueFrom($row, ['Aciklama']),
            ];
        }, $rows);
    }

    /**
     * @return array{il:string,ilce:string,mahalle:string}
     */
    private function konumHiyerarsi(PDO $pdo, int $destinationId, string $fallbackMahalle): array
    {
        $konum = [
            'il' => '',
            'ilce' => '',
            'mahalle' => $fallbackMahalle,
        ];

        if ($destinationId <= 0) {
            return $konum;
        }

        $row = $this->fetchOne(
            $pdo,
            "SELECT
                d.baslik AS mahalle,
                p.baslik AS ilce,
                gp.baslik AS il
             FROM destinations d
             LEFT JOIN destinations p ON p.id = d.cat
             LEFT JOIN destinations gp ON gp.id = p.cat
             WHERE d.id = :id",
            [':id' => $destinationId]
        );

        if (!is_array($row)) {
            return $konum;
        }

        return [
            'il' => $this->firstValueFrom($row, ['il']),
            'ilce' => $this->firstValueFrom($row, ['ilce']),
            'mahalle' => $this->firstValueFrom($row, ['mahalle']),
        ];
    }

    /**
     * @param array<string,mixed> $rs
     * @return array<int,array<string,mixed>>
     */
    private function konumNotlari(PDO $pdo, array $rs): array
    {
        $items = [];
        foreach ($this->fetchSites($pdo) as $site) {
            $siteId = (int) ($site['id'] ?? 0);
            if ($siteId <= 0) {
                continue;
            }

            $suffix = $this->safeDbTableSuffix((string) ($site['dbtable'] ?? ''));
            $column = 'konum_not' . $suffix;
            $note = $this->firstNonEmptyValue($rs, [$column]);
            if ($note === '') {
                continue;
            }

            $items[] = [
                'site_id' => $siteId,
                'site' => $site['site'] ?? '',
                'kisa' => $site['kisa'] ?? '',
                'dbtable' => $suffix,
                'name' => $column,
                'not' => $note,
            ];
        }

        return $items;
    }

    /**
     * @return array<int,array<string,mixed>>
     */
    private function fetchSites(PDO $pdo): array
    {
        try {
            $sites = $this->fetchAll(
                $pdo,
                'SELECT id, site, kisa, dbtable FROM sites ORDER BY id ASC'
            );
            if ($sites) {
                return $sites;
            }
        } catch (\PDOException $e) {
        }

        global $SITES;
        if (isset($SITES) && is_array($SITES)) {
            $sites = [];
            foreach ($SITES as $id => $site) {
                if (!is_array($site)) {
                    continue;
                }

                $sites[] = [
                    'id' => (int) $id,
                    'site' => $site['site'] ?? ('Site ' . (int) $id),
                    'kisa' => $site['kisa'] ?? '',
                    'dbtable' => $site['dbtable'] ?? '',
                ];
            }

            if ($sites) {
                return $sites;
            }
        }

        return [[
            'id' => 1,
            'site' => 'Site 1',
            'kisa' => '',
            'dbtable' => '',
        ]];
    }

    /**
     * @param array<int,array<string,mixed>> $rows
     * @param array<string,mixed> $home
     * @return array<int,array<string,mixed>>
     */
    private function resimler(array $rows, array $home): array
    {
        // Config homes_image_property_urls aciksa yeni CDN yapisi: /property/small/{villaId}/{dosya}. Resizer once
        // uploads/product/{villaId}/ altina, yoksa eski duz uploads/ klasorune bakar; eski fotograflar da bu adresle gorunur.
        $homeId = (int) ($home['id'] ?? 0);
        $cdnBase = \App\Support\Uploads::homeImageBase((defined('Cdn') ? (string) constant('Cdn') : '') . '/uploads/small/', $homeId, $this->app);
        $kapakMap = $this->selectedStringMap($this->firstNonEmptyValue($home, ['resim']), ',');
        $images = [];

        foreach ($rows as $row) {
            $filename = trim((string) ($row['filename'] ?? ''));
            if ($filename === '') {
                continue;
            }

            $images[] = [
                'id' => (int) ($row['UploadId'] ?? $row['uploadID'] ?? $row['uploadId'] ?? 0),
                'fileName' => $filename,
                'url' => $cdnBase . $filename,
                'aciklama' => $this->firstNonEmptyValue($row, ['aciklama']),
                'sira' => (int) ($row['sira'] ?? 0),
                'kapak' => isset($kapakMap[$filename]),
            ];
        }

        return $images;
    }

    /**
     * @param array<string,mixed> $row
     * @param array<int,string> $keys
     * @return array<int,string>
     */
    private function filledValues(array $row, array $keys): array
    {
        $values = [];
        foreach ($keys as $key) {
            $value = isset($row[$key]) ? trim((string) $row[$key]) : '';
            if ($value !== '') {
                $values[] = $value;
            }
        }

        return array_values(array_unique($values));
    }

    private function currencyCode($value): string
    {
        $currency = strtolower(trim((string) $value));

        switch ($currency) {
            case 'tl':
            case 'try':
                return 'TRY';

            case 'dolar':
            case 'usd':
                return 'USD';

            case 'euro':
            case 'eur':
                return 'EUR';

            case 'pound':
            case 'gbp':
                return 'GBP';

            default:
                return $currency !== '' ? strtoupper($currency) : '';
        }
    }

    /**
     * @param mixed $value
     */
    private function paymentType($value): string
    {
        $paymentType = strtolower(trim((string) $value));

        return in_array($paymentType, ['advance', 'all'], true) ? $paymentType : 'default';
    }

    /**
     * @param mixed $value
     * @return array{id:string,title:string}
     */
    private function selectedPaymentType($value): array
    {
        $paymentType = $this->paymentType($value);
        $titles = [
            'default' => 'Normal',
            'advance' => 'Ön Ödeme',
            'all' => 'Tamamı',
        ];

        return [
            'id' => $paymentType,
            'title' => $titles[$paymentType],
        ];
    }

    /**
     * @return array<int,array{id:int,code:string}>
     */
    private function currencies(PDO $pdo): array
    {
        if ($this->tableExists($pdo, 'Finance', 'Currency')) {
            $rows = $this->fetchAll(
                $pdo,
                "SELECT CurrencyId AS id,
                        CurrencyCode AS code
                 FROM Finance.Currency
                 WHERE IsDeleted = 0
                 ORDER BY SortOrder ASC, CurrencyId ASC"
            );

            $items = [];
            foreach ($rows as $row) {
                $items[] = [
                    'id' => (int) ($row['id'] ?? 0),
                    'code' => (string) ($row['code'] ?? ''),
                ];
            }

            if ($items !== []) {
                return $items;
            }
        }

        return [
            ['id' => 1, 'code' => 'TRY'],
            ['id' => 2, 'code' => 'USD'],
            ['id' => 3, 'code' => 'EUR'],
            ['id' => 4, 'code' => 'GBP'],
        ];
    }

    /**
     * @param array<string,mixed> $row
     * @return array<string,mixed>
     */
    private function withoutS2Fields(array $row): array
    {
        return array_filter(
            $row,
            static function ($key): bool {
                $key = (string) $key;

                return substr($key, -3) !== '_s2';
            },
            ARRAY_FILTER_USE_KEY
        );
    }

    /**
     * @param array<string,mixed> $row
     * @param array<int,string> $keys
     */
    private function firstValueFrom(array $row, array $keys): string
    {
        foreach ($keys as $key) {
            if (isset($row[$key]) && trim((string) $row[$key]) !== '') {
                return (string) $row[$key];
            }
        }

        return '';
    }

    /**
     * @param array<string,mixed> $row
     * @param array<int,string> $keys
     */
    private function firstNonEmptyValue(array $row, array $keys): string
    {
        foreach ($keys as $key) {
            if (isset($row[$key]) && trim((string) $row[$key]) !== '') {
                return (string) $row[$key];
            }
        }

        return '';
    }

    /**
     * @return array<int,bool>
     */
    private function selectedIdMap(string $value, string $delimiter): array
    {
        $map = [];
        foreach (explode($delimiter, $value) as $part) {
            $part = trim($part);
            if ($part === '' || !is_numeric($part)) {
                continue;
            }

            $id = (int) $part;
            if ($id > 0) {
                $map[$id] = true;
            }
        }

        return $map;
    }

    /**
     * @return array<string,bool>
     */
    private function selectedStringMap(string $value, string $delimiter): array
    {
        $map = [];
        foreach (explode($delimiter, $value) as $part) {
            $part = trim($part);
            if ($part === '') {
                continue;
            }

            $map[$part] = true;
        }

        return $map;
    }

    /**
     * @param array<string,mixed> $owner
     * @param array<string,mixed> $home
     */
    private function ownerFullName(array $owner, array $home): string
    {
        $name = trim((string) ($owner['ad'] ?? $home['evsadi'] ?? '') . ' ' . (string) ($owner['soyad'] ?? $home['evssoyadi'] ?? ''));

        return $name !== '' ? $name : '';
    }

    /**
     * @param array<int,array<string,mixed>> $parents
     * @return array<int,array<int,array<string,mixed>>>
     */
    private function fetchTipAltKategoriler(PDO $pdo, array $parents): array
    {
        $rows = [];
        foreach ($parents as $parent) {
            $cat = (int) ($parent['id'] ?? 0);
            if ($cat <= 0) {
                continue;
            }

            $rows[$cat] = $this->fetchAll(
                $pdo,
                'SELECT id, baslik FROM tip WHERE cat = :cat AND aktif = 1 ORDER BY baslik ASC',
                [':cat' => $cat]
            );
        }

        return $rows;
    }

    /**
     * @param array<int,array<string,mixed>> $parents
     * @return array<int,array<int,array<string,mixed>>>
     */
    private function fetchDestinationsHierarchy(PDO $pdo, array $parents): array
    {
        $rows = [];
        foreach ($parents as $parent) {
            $cat = (int) ($parent['id'] ?? 0);
            if ($cat <= 0) {
                continue;
            }

            $children = $this->fetchAll(
                $pdo,
                'SELECT id, baslik FROM destinations WHERE cat = :cat AND aktif = 1 ORDER BY baslik ASC',
                [':cat' => $cat]
            );

            $rows[$cat] = [];
            foreach ($children as $child) {
                $childId = (int) ($child['id'] ?? 0);
                if ($childId <= 0) {
                    continue;
                }

                $rows[$cat][] = [
                    'd2' => ['baslik' => $child['baslik'] ?? ''],
                    'd3' => $this->fetchAll(
                        $pdo,
                        'SELECT baslik FROM destinations WHERE cat = :cat AND aktif = 1 ORDER BY baslik ASC',
                        [':cat' => $childId]
                    ),
                ];
            }
        }

        return $rows;
    }

    private function safeDbTableSuffix(string $suffix): string
    {
        if ($suffix === '' || preg_match('/^_[A-Za-z0-9]+$/', $suffix) === 1) {
            return $suffix;
        }

        return '';
    }
}
