<?php

declare(strict_types=1);

namespace App\Controller;

use App\Support\HomesExtraFields;

/*
 * Arama filtreleri kaynağı.
 *   GET /backend-api/filters
 * Villa tipleri, özellikler, bölge ağacı ve statik filtreleri döner.
 * (Eski get-filters.php taşınmış hâli.)
 */
final class FiltersController extends Controller
{
    /**
     * @Get
     */
    public function index(): void
    {
        $pdo = $this->db->pdo();
        $siteId = $this->siteId();
        $siteName = $this->siteName($siteId);
        $activeSite = [
            'id' => $siteId,
            'siteadi' => $siteName,
        ];
        $titleColumn = $this->titleColumn($siteId);

        // Villa tipleri
        $types = $pdo->query(
            "SELECT id, {$titleColumn} AS baslik FROM tip WHERE aktif=1 AND search=1 AND cat != 0 ORDER BY siralama ASC"
        )->fetchAll();

        // Özellikler
        $features = $pdo->query(
            "SELECT id, {$titleColumn} AS baslik FROM ozellikler WHERE aktif=1 ORDER BY siralama ASC"
        )->fetchAll();

        // Bölgeler (hiyerarşik ağaç)
        $allDestinations = $pdo->query(
            "SELECT id, {$titleColumn} AS baslik, cat FROM destinations WHERE aktif=1 ORDER BY siralama ASC"
        )->fetchAll();

        $regions = $this->buildRegionTree($allDestinations);

        $this->response->success([
            'site' => $activeSite,
            'active_site' => $activeSite,
            'sites' => $this->sites(),
            'siteadi' => $siteName,
            'types'    => $types,
            'features' => $features,
            'regions'  => $regions,
            // true: villa aramasinda "Sadece bizde" filtresi gosterilir (Config'de secili + homes.sadece_bizde var).
            'only_us'  => HomesExtraFields::onlyUsEnabled($pdo, $this->app),
            'static_filters' => [
                'currencies' => [
                    ['id' => 'tl', 'label' => 'TL'],
                    ['id' => 'dolar', 'label' => 'USD'],
                    ['id' => 'euro', 'label' => 'EUR'],
                    ['id' => 'pound', 'label' => 'GBP'],
                ],
                'capacities' => range(1, 15),
                'order_by' => [
                    ['id' => 0, 'label' => 'Gelişmiş Sıralama'],
                    ['id' => 1, 'label' => 'Tarihe Göre (Önce En Eski)'],
                    ['id' => 2, 'label' => 'Tarihe Göre (Önce En Yeni)'],
                    ['id' => 3, 'label' => 'Fiyata Göre (Önce En Düşük)'],
                    ['id' => 4, 'label' => 'Fiyata Göre (Önce En Yüksek)'],
                    ['id' => 5, 'label' => 'Kişiye Göre (Önce En Az)'],
                    ['id' => 6, 'label' => 'Kişiye Göre (Önce En Çok)'],
                ],
                'gavel_rules' => [
                    // Id'ler HomesController belgeDurumu ile eslesir; sira ekrandaki siradir.
                    ['id' => 1, 'label' => '7464 Satışa Açık Süreli Belgeli Emlaklar'],
                    ['id' => 2, 'label' => '7464 Satışa Açık Süresiz Belgeli Emlaklar'],
                    ['id' => 4, 'label' => '7464 Satışa Kapalı Süreli Belgeli Emlaklar'],
                    ['id' => 5, 'label' => '7464 Satışa Kapalı Süresiz Belgeli Emlaklar'],
                    ['id' => 3, 'label' => '7464 Belgesiz Emlaklar'],
                    ['id' => 0, 'label' => 'Tümü'],
                ],
                'calendar_rules' => [
                    ['id' => 0, 'label' => 'Tümü'],
                    ['id' => 1, 'label' => 'Takvim Kuralına Göre'],
                ],
            ],
        ]);
    }

    /**
     * Rezervasyon listeleme ekranindaki dropdown filtrelerini dondurur.
     *
     * @Get("reservations")
     */
    public function reservations(): void
    {
        $pdo = $this->db->pdo();

        $homes = $pdo->query(
            "SELECT id, baslik
             FROM homes
             ORDER BY baslik ASC"
        )->fetchAll();

        $salesChannels = $pdo->query(
            "SELECT id, baslik
             FROM satis_kanallari
             ORDER BY baslik ASC"
        )->fetchAll();

        $sites = [];
        try {
            $sitesRaw = $pdo->query(
                "SELECT id, site
                 FROM sites
                  
                 ORDER BY id ASC"
            )->fetchAll();

            $sites = array_map(function (array $row): array {
                return [
                    'id'    => $row['id'],
                    'label' => $row['site'],
                ];
            }, $sitesRaw);
        } catch (\PDOException $e) {
            $sites = [];
        }

        $agencyOptions = array_merge(
            array_map(function (array $row): array {
                return [
                    'id' => $row['id'],
                    'label' => $row['label'],
                    'type' => 'site',
                ];
            }, $sites),
            array_map(function (array $row): array {
                return [
                    'id' => (string) $row['id'],
                    'label' => $row['baslik'],
                    'type' => 'satis_kanali',
                ];
            }, $salesChannels)
        );

        $subAgencies = [];
        if (!empty($this->app['reservation_filters_use_acenta_users'])) {
            try {
                $subAgencies = $pdo->query(
                    "SELECT id, agencyName
                     FROM acenta_users
                     ORDER BY agencyName ASC"
                )->fetchAll();
            } catch (\PDOException $e) {
                $subAgencies = [];
            }
        }

        $this->response->success([
            'homes' => $homes,
            'satis_kanallari' => $salesChannels,
            'sites' => $sites,
            'acentalar' => $agencyOptions,
            'alt_acentalar' => $subAgencies,
            'acenta_users' => $subAgencies,
            'table_colons' => $this->reservationTableColumns(),
            'static_filters' => [
                'durum' => array_merge([
                    ['id' => 0, 'label' => 'Onay Bekliyor'],
                    ['id' => 1, 'label' => 'Ödeme Bekliyor'],
                    ['id' => 2, 'label' => 'Süresi Doldu'],
                    ['id' => 3, 'label' => 'Onaylı'],
                    ['id' => 4, 'label' => 'İptal'],
                    ['id' => 5, 'label' => 'Silinenler'],
                    ['id' => 6, 'label' => 'Açık Rezervasyon'],
                ], filter_var($this->app['reservation_filters_use_status_log'] ?? false, FILTER_VALIDATE_BOOLEAN)
                    ? [['id' => 7, 'label' => 'Onaydan İptale Geçenler']]
                    : []),
                'odemesekli' => [
                    ['id' => 1, 'label' => 'Kredi Kartı'],
                    ['id' => 2, 'label' => 'Havale'],
                    ['id' => 3, 'label' => 'Western Union'],
                    ['id' => 4, 'label' => 'Sanal Kart'],
                    ['id' => 5, 'label' => 'Sanal Havale'],
                    ['id' => 6, 'label' => 'Nakit'],
                ],
                'odemeturu' => [
                    ['id' => 1, 'label' => 'Ön Ödeme'],
                    ['id' => 2, 'label' => 'Tamamı'],
                ],
                'kisibilgileri' => [
                    ['id' => '1', 'label' => 'Girilenler'],
                    ['id' => '2', 'label' => 'Girilmeyenler'],
                ],
                'gavelkurali' => [
                    ['id' => 1, 'label' => '7464 Satışa Açık Süreli Belgeli Emlaklar'],
                    ['id' => 2, 'label' => '7464 Satışa Açık Süresiz Belgeli Emlaklar'],
                    ['id' => 3, 'label' => '7464 Belgesiz Emlaklar'],
                ],
            ],
        ]);
    }

    /**
     * Homes management list filters.
     *
     * @Get("homes-management")
     */
    public function homesManagement(): void
    {
        $pdo = $this->db->pdo();

        $types = $pdo->query(
            "SELECT id, baslik AS title
             FROM tip
             ORDER BY baslik ASC"
        )->fetchAll();

        $destinations = $pdo->query(
            "SELECT id, baslik AS title, cat AS parent_id
             FROM destinations
             ORDER BY baslik ASC"
        )->fetchAll();

        $regions = [];
        foreach ($destinations as $destination) {
            if ((int) $destination['parent_id'] === 0) {
                $regions[] = [
                    'id' => (int) $destination['id'],
                    'title' => $destination['title'] . ' / Tumu',
                    'parent_id' => 0,
                ];
                continue;
            }

            foreach ($destinations as $parent) {
                if ((int) $parent['id'] === (int) $destination['parent_id']) {
                    $regions[] = [
                        'id' => (int) $destination['id'],
                        'title' => $parent['title'] . ' / ' . $destination['title'],
                        'parent_id' => (int) $destination['parent_id'],
                    ];
                    break;
                }
            }
        }

        $currentYear = (int) date('Y');
        $years = range($currentYear, $currentYear + 3);
        $typeOptions = array_map(function (array $row): array {
            return [
                'id' => (int) $row['id'],
                'title' => $row['title'],
            ];
        }, $types);

        $this->response->success([
            // 'types' => $typeOptions,
            'tipler' => $typeOptions,
            // 'regions' => $regions,
            'bolgeler' => $regions,
            // 'years' => $years,
            'yillar' => $years,
            'table_colons' => $this->homesManagementTableColumns(),
            'static_filters' => [
                // 'type' => $typeOptions,
                // 'active' => [
                //     ['id' => '', 'title' => 'Tumu'],
                //     ['id' => '1', 'title' => 'Aktif'],
                //     ['id' => '0', 'title' => 'Pasif'],
                //     ['id' => '2', 'title' => 'Aktif - Takvime Bagli'],
                //     ['id' => '3', 'title' => 'Pasif - Takvime Bagli'],
                //     ['id' => '4', 'title' => 'Aktif - Takvime Bagli Degil'],
                //     ['id' => '5', 'title' => 'Pasif - Takvime Bagli Degil'],
                // ],
                // 'showcase' => [
                //     ['id' => '', 'title' => 'Tumu'],
                //     ['id' => '1', 'title' => 'Aktif'],
                //     ['id' => '0', 'title' => 'Pasif'],
                // ],
                // 'favorite' => [
                //     ['id' => '', 'title' => 'Tumu'],
                //     ['id' => '1', 'title' => 'Aktif'],
                //     ['id' => '0', 'title' => 'Pasif'],
                // ],
                // 'opportunity' => [
                //     ['id' => '', 'title' => 'Tumu'],
                //     ['id' => '1', 'title' => 'Aktif'],
                //     ['id' => '0', 'title' => 'Pasif'],
                // ],
                // 'last_minute' => [
                //     ['id' => '', 'title' => 'Tumu'],
                //     ['id' => '1', 'title' => 'Var'],
                //     ['id' => '0', 'title' => 'Yok'],
                // ],
                // 'missing_year' => [
                //     ['id' => '0', 'title' => 'Sezon Var'],
                //     ['id' => '1', 'title' => 'Sezon Yok'],
                // ],
                // 'document' => [
                //     ['id' => 'active', 'title' => 'Belge Aktif'],
                //     ['id' => 'passive', 'title' => 'Belge Pasif'],
                //     ['id' => 'document', 'title' => 'Belge Numarasi Var'],
                //     ['id' => 'document-no', 'title' => 'Belge Numarasi Yok'],
                //     ['id' => 'application', 'title' => 'Basvuru Numarasi Var'],
                //     ['id' => 'application-no', 'title' => 'Basvuru Numarasi Yok'],
                //     ['id' => 'temporary', 'title' => 'Sureli Belge'],
                //     ['id' => 'permanent', 'title' => 'Suresiz Belge'],
                // ],
                // 'sort' => [
                //     ['id' => '1', 'title' => 'Siralama Artan'],
                //     ['id' => '2', 'title' => 'Siralama Azalan'],
                //     ['id' => '3', 'title' => 'ID Artan'],
                //     ['id' => '4', 'title' => 'ID Azalan'],
                // ],
                'tip' => $typeOptions,
                'aktif' => [
                    ['id' => '', 'title' => 'Tumu'],
                    ['id' => '1', 'title' => 'Aktif'],
                    ['id' => '0', 'title' => 'Pasif'],
                    ['id' => '2', 'title' => 'Aktif - Takvime Bagli'],
                    ['id' => '3', 'title' => 'Pasif - Takvime Bagli'],
                    ['id' => '4', 'title' => 'Aktif - Takvime Bagli Degil'],
                    ['id' => '5', 'title' => 'Pasif - Takvime Bagli Degil'],
                ],
                'vitrin' => [
                    ['id' => '', 'title' => 'Tumu'],
                    ['id' => '1', 'title' => 'Aktif'],
                    ['id' => '0', 'title' => 'Pasif'],
                ],
                'favori' => [
                    ['id' => '', 'title' => 'Tumu'],
                    ['id' => '1', 'title' => 'Aktif'],
                    ['id' => '0', 'title' => 'Pasif'],
                ],
                'firsat' => [
                    ['id' => '', 'title' => 'Tumu'],
                    ['id' => '1', 'title' => 'Aktif'],
                    ['id' => '0', 'title' => 'Pasif'],
                ],
                'sondakika' => [
                    ['id' => '', 'title' => 'Tumu'],
                    ['id' => '1', 'title' => 'Var'],
                    ['id' => '0', 'title' => 'Yok'],
                ],
                'yilrw' => [
                    ['id' => '0', 'title' => 'Sezon Var'],
                    ['id' => '1', 'title' => 'Sezon Yok'],
                ],
                'gavelBelge' => array_merge([
                    ['id' => 'active', 'title' => 'Belge Aktif'],
                    ['id' => 'passive', 'title' => 'Belge Pasif'],
                    ['id' => 'document', 'title' => 'Belge Numarasi Var'],
                    ['id' => 'document-no', 'title' => 'Belge Numarasi Yok'],
                    ['id' => 'verified', 'title' => 'Belge Numarasi Var - Suresiz'],
                    ['id' => 'unverified', 'title' => 'Belge Numarasi Var - Sureli'],
                    ['id' => 'application', 'title' => 'Basvuru Numarasi Var'],
                    ['id' => 'application-no', 'title' => 'Basvuru Numarasi Yok'],
                    ['id' => 'temporary', 'title' => 'Sureli Belge'],
                    ['id' => 'permanent', 'title' => 'Suresiz Belge'],
                ], $this->gavelDurationIsZeroBased()
                    // 0/1 tutan kolonda bos deger suresiz sayildigi icin "belirtilmemis" secenegi yok
                    ? []
                    : [['id' => 'unspecified', 'title' => 'Sure Belirtilmemis']]),
                'sira' => [
                    ['id' => '1', 'title' => 'Siralama Artan'],
                    ['id' => '2', 'title' => 'Siralama Azalan'],
                    ['id' => '3', 'title' => 'ID Artan'],
                    ['id' => '4', 'title' => 'ID Azalan'],
                ],
            ],
            // 'query_params' => [
            //     'page',
            //     'per_page',
            //     'keyword',
            //     'title',
            //     'region',
            //     'type',
            //     'active',
            //     'showcase',
            //     'favorite',
            //     'opportunity',
            //     'last_minute',
            //     'year',
            //     'missing_year',
            //     'document',
            //     'sort',
            // ],
            'legacy_query_params' => [
                'sayfa',
                'kelime',
                'baslik',
                'bolge',
                'tip',
                'aktif',
                'vitrin',
                'favori',
                'firsat',
                'sondakika',
                'yil',
                'yilrw',
                'gavelBelge',
                'sira',
            ],
        ]);
    }

    /**
     * HomesManagementController tarafindan donen liste alanlari.
     *
     * @return array<int,array{id:string,baslik:string}>
     */
    private function homesManagementTableColumns(): array
    {
        return [
            ['id' => 'id', 'baslik' => 'ID'],
            ['id' => 'code', 'baslik' => 'Kod'],
            ['id' => 'title', 'baslik' => 'Baslik'],
            ['id' => 'gavel_title', 'baslik' => '7464 Baslik'],
            ['id' => 'sort_order', 'baslik' => 'Siralama'],
            ['id' => 'image', 'baslik' => 'Resim'],
            ['id' => 'active', 'baslik' => 'Aktif'],
            ['id' => 'showcase', 'baslik' => 'Vitrin'],
            ['id' => 'favorite', 'baslik' => 'Favori'],
            ['id' => 'opportunity', 'baslik' => 'Firsat'],
            ['id' => 'region_id', 'baslik' => 'Bolge ID'],
            ['id' => 'region_title', 'baslik' => 'Bolge'],
            ['id' => 'document_passive', 'baslik' => 'Belge Pasif'],
            ['id' => 'document_button_class', 'baslik' => 'Belge Buton Sinifi'],
            ['id' => 'rental_calendar', 'baslik' => 'Kiralama Takvimi'],
            ['id' => 'rental_calendar_price_sync', 'baslik' => 'Takvim Fiyat Guncelleme'],
            ['id' => 'has_season', 'baslik' => 'Sezon Var'],
        ];
    }

    /**
     * ASP siparis_yonetimi.asp table_colons secenekleri.
     *
     * @return array<int,array{id:string,baslik:string}>
     */
    private function reservationTableColumns(): array
    {
        return [
            ['id' => 'rezNo', 'baslik' => 'Rez. No'],
            ['id' => 'evadi', 'baslik' => 'Villa Adı'],
            ['id' => 'musteri', 'baslik' => 'Müşteri Adı'],
            ['id' => 'telefon', 'baslik' => 'Telefon'],
            ['id' => 'islemTarihi', 'baslik' => 'Rez. Tarihi'],
            ['id' => 'girisTarihi', 'baslik' => 'Giriş Tarihi'],
            ['id' => 'cikisTarihi', 'baslik' => 'Çıkış Tarihi'],
            ['id' => 'toplamTutar', 'baslik' => 'Toplam Tutar'],
            ['id' => 'onOdeme', 'baslik' => 'Ön Ödeme'],
            ['id' => 'temizlik', 'baslik' => 'Temizlik'],
            ['id' => 'odemeSekli', 'baslik' => 'Ödeme Şekli'],
            ['id' => 'kalan', 'baslik' => 'Kalan'],
            ['id' => 'durum', 'baslik' => 'Durum'],
            ['id' => 'acentaRezNo', 'baslik' => 'Acenta Rez. No'],
            ['id' => 'acentaVillaAdi', 'baslik' => 'Acenta Villa Adı'],
            ['id' => 'acentaRezTarihi', 'baslik' => 'Acenta Rez. Tarihi'],
            ['id' => 'acentaRezToplamTutar', 'baslik' => 'Acenta Rez. Toplam Tutar'],
            ['id' => 'acentaRezKomisyon', 'baslik' => 'Acenta Rez. Komisyon'],
            ['id' => 'acentaRezDurum', 'baslik' => 'Acenta Rez. Durum'],
            ['id' => 'gece', 'baslik' => 'Gece'],
            ['id' => 'satis', 'baslik' => 'Satış'],
            ['id' => 'alis', 'baslik' => 'Alış'],
            ['id' => 'kar', 'baslik' => 'Kar'],
            ['id' => 'odenen', 'baslik' => 'Ödenen'],
            ['id' => 'odenenOran', 'baslik' => 'Ödenen Oran'],
            ['id' => 'odemeTarihi', 'baslik' => 'Ödeme Tarihi'],
            ['id' => 'doviz', 'baslik' => 'Döviz'],
            ['id' => 'kur', 'baslik' => 'Kur'],
        ];

        return [
            ['id' => 'rezNo', 'label' => 'Rez. No', 'default' => true, 'orderable' => true, 'class' => 'width-51px'],
            ['id' => 'evadi', 'label' => 'Villa Adı', 'default' => true, 'orderable' => true, 'class' => 'default'],
            ['id' => 'musteri', 'label' => 'Müşteri Adı', 'default' => true, 'orderable' => true, 'class' => 'default'],
            ['id' => 'telefon', 'label' => 'Telefon', 'default' => true, 'orderable' => true, 'class' => 'default'],
            ['id' => 'islemTarihi', 'label' => 'Rez. Tarihi', 'default' => true, 'orderable' => true, 'class' => 'default'],
            ['id' => 'girisTarihi', 'label' => 'Giriş Tarihi', 'default' => true, 'orderable' => true, 'class' => 'default'],
            ['id' => 'cikisTarihi', 'label' => 'Çıkış Tarihi', 'default' => true, 'orderable' => true, 'class' => 'default'],
            ['id' => 'toplamTutar', 'label' => 'Toplam Tutar', 'default' => true, 'orderable' => true, 'class' => 'default'],
            ['id' => 'onOdeme', 'label' => 'Ön Ödeme', 'default' => true, 'orderable' => true, 'class' => 'default'],
            ['id' => 'temizlik', 'label' => 'Temizlik', 'default' => false, 'orderable' => true, 'class' => 'default'],
            ['id' => 'odemeSekli', 'label' => 'Ödeme Şekli', 'default' => true, 'orderable' => true, 'class' => 'default'],
            ['id' => 'kalan', 'label' => 'Kalan', 'default' => true, 'orderable' => true, 'class' => 'default'],
            ['id' => 'durum', 'label' => 'Durum', 'default' => true, 'orderable' => true, 'class' => 'default'],
            ['id' => 'acentaRezNo', 'label' => 'Acenta Rez. No', 'default' => false, 'orderable' => true, 'class' => 'default'],
            ['id' => 'acentaVillaAdi', 'label' => 'Acenta Villa Adı', 'default' => false, 'orderable' => true, 'class' => 'default'],
            ['id' => 'acentaRezTarihi', 'label' => 'Acenta Rez. Tarihi', 'default' => false, 'orderable' => true, 'class' => 'default'],
            ['id' => 'acentaRezToplamTutar', 'label' => 'Acenta Rez. Toplam Tutar', 'default' => false, 'orderable' => true, 'class' => 'default'],
            ['id' => 'acentaRezKomisyon', 'label' => 'Acenta Rez. Komisyon', 'default' => false, 'orderable' => true, 'class' => 'default'],
            ['id' => 'acentaRezDurum', 'label' => 'Acenta Rez. Durum', 'default' => false, 'orderable' => true, 'class' => 'default'],
            ['id' => 'gece', 'label' => 'Gece', 'default' => false, 'orderable' => true, 'class' => 'default'],
            ['id' => 'satis', 'label' => 'Satış', 'default' => false, 'orderable' => true, 'class' => 'default'],
            ['id' => 'alis', 'label' => 'Alış', 'default' => false, 'orderable' => true, 'class' => 'default'],
            ['id' => 'kar', 'label' => 'Kar', 'default' => false, 'orderable' => true, 'class' => 'default'],
            ['id' => 'odenen', 'label' => 'Ödenen', 'default' => false, 'orderable' => true, 'class' => 'default'],
            ['id' => 'odenenOran', 'label' => 'Ödenen Oran', 'default' => false, 'orderable' => true, 'class' => 'default'],
            ['id' => 'odemeTarihi', 'label' => 'Ödeme Tarihi', 'default' => false, 'orderable' => true, 'class' => 'default'],
            ['id' => 'doviz', 'label' => 'Döviz', 'default' => false, 'orderable' => true, 'class' => 'default'],
            ['id' => 'kur', 'label' => 'Kur', 'default' => false, 'orderable' => true, 'class' => 'default'],
        ];
    }

    /**
     * Duz destinasyon listesini ust/alt bolge agacina cevirir (cat = ust id).
     *
     * @param array<int,array> $destinations
     * @return array<int,array>
     */
    private function buildRegionTree(array $destinations): array
    {
        $map = [];
        foreach ($destinations as $dest) {
            $dest['sub_regions'] = [];
            $map[$dest['id']] = $dest;
        }

        $regions = [];
        foreach ($destinations as $dest) {
            if ((int) $dest['cat'] === 0) {
                $regions[] = &$map[$dest['id']];
            } elseif (isset($map[$dest['cat']])) {
                $map[$dest['cat']]['sub_regions'][] = &$map[$dest['id']];
            }
        }
        unset($dest);

        return $regions;
    }

    private function siteId(): int
    {
        foreach (['site', 'Site', 'site_id', 'SiteId', 'siteId', 'currentSite', 'currentSiteId'] as $key) {
            $value = $this->request->query($key);
            if ($value === null) {
                $value = $this->request->input($key);
            }
            if (is_numeric($value) && (int) $value > 0) {
                return (int) $value;
            }
        }

        foreach (['X-Site', 'X-Site-Id', 'X-Current-Site', 'X-Current-Site-Id'] as $header) {
            $value = $this->request->header($header);
            if (is_numeric($value) && (int) $value > 0) {
                return (int) $value;
            }
        }

        $detectedSite = $this->siteIdFromRequestHost();
        if ($detectedSite > 0) {
            return $detectedSite;
        }

        return defined('PRICE_SITE') ? max(1, (int) constant('PRICE_SITE')) : 1;
    }

    private function siteName(int $siteId): string
    {
        $table = $siteId === 2 ? 'genel_s2' : 'genel';

        try {
            $row = $this->db->pdo()->query("SELECT TOP 1 siteadi FROM {$table}")->fetch(\PDO::FETCH_ASSOC);
        } catch (\PDOException $e) {
            return '';
        }

        return is_array($row) ? trim((string) ($row['siteadi'] ?? '')) : '';
    }

    /**
     * @return array<int,array{id:int,siteadi:string}>
     */
    private function sites(): array
    {
        return [
            [
                'id' => 1,
                'siteadi' => $this->siteName(1),
            ],
            [
                'id' => 2,
                'siteadi' => $this->siteName(2),
            ],
        ];
    }

    private function titleColumn(int $siteId): string
    {
        return 'baslik' . $this->siteSuffix($siteId);
    }

    private function siteSuffix(int $siteId): string
    {
        if ($siteId <= 1) {
            return '';
        }

        $suffixes = $this->app['site_column_suffixes'] ?? [];
        $suffix = is_array($suffixes)
            ? (string) ($suffixes[$siteId] ?? ($suffixes[(string) $siteId] ?? ('_s' . $siteId)))
            : '_s' . $siteId;

        return preg_match('/^_[A-Za-z0-9]+$/', $suffix) === 1 ? $suffix : '';
    }

    private function siteIdFromRequestHost(): int
    {
        $requestHosts = array_filter([
            $this->hostFromUrl($_SERVER['HTTP_ORIGIN'] ?? ''),
            $this->hostFromUrl($_SERVER['HTTP_REFERER'] ?? ''),
            $this->hostFromUrl($_SERVER['HTTP_HOST'] ?? ''),
        ]);
        if ($requestHosts === []) {
            return 0;
        }

        $site2Host = $this->siteDomainHost(2);
        if ($site2Host === '') {
            return 0;
        }

        foreach ($requestHosts as $host) {
            if ($host === $site2Host) {
                return 2;
            }
        }

        return 0;
    }

    private function siteDomainHost(int $siteId): string
    {
        $queries = $this->app['homes_site_domain_queries'] ?? [];
        $query = is_array($queries)
            ? (string) ($queries[$siteId] ?? ($queries[(string) $siteId] ?? ''))
            : '';
        if (trim($query) === '' && $siteId === 2) {
            $query = 'SELECT TOP 1 domain FROM genel_s2';
        }

        try {
            $row = $this->db->pdo()->query($query)->fetch(\PDO::FETCH_ASSOC);
        } catch (\PDOException $e) {
            return '';
        }

        return is_array($row) ? $this->hostFromUrl((string) ($row['domain'] ?? reset($row))) : '';
    }

    private function hostFromUrl(string $value): string
    {
        $value = trim($value);
        if ($value === '') {
            return '';
        }
        if (preg_match('#^https?://#i', $value) !== 1) {
            $value = 'https://' . $value;
        }

        $host = parse_url($value, PHP_URL_HOST);
        if (!is_string($host) || $host === '') {
            return '';
        }

        return preg_replace('/^www\./i', '', strtolower($host)) ?: '';
    }
}
