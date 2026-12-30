<?php

declare(strict_types=1);

namespace App\Controller;

use App\Support\HomesCode;
use App\Support\HomesDiscountTypes;
use App\Support\HomesEmptySeasons;
use App\Support\HomesExtraFields;
use App\Support\UploadLimits;
use PDO;

/*
 * Homes management detail form contract.
 * Detail sayfasinda yeni kayit eklemek veya mevcut kaydi guncellemek icin
 * frontend'in gonderecegi alan adlarini ve beklenen veri tiplerini doner.
 */
final class HomesManagementDetailDataController extends Controller
{
    /**
     * Detay sayfasi create/update payload sozlesmesini listeler.
     *
     * @Get
     * @query mode string create veya update
     * @query id int Opsiyonel emlak ID. Gonderilirse secili degerler de doner.
     */
    public function index(): void
    {
        $mode = strtolower(trim((string) $this->request->query('mode', 'update')));
        if ($mode !== 'create' && $mode !== 'update') {
            $mode = 'update';
        }

        $pdo = $this->db->pdo();
        $sites = $this->fetchSites($pdo);
        $home = $this->home($pdo, (int) $this->request->query('id', 0));
        $selectableData = $this->selectableData($pdo, $home, $sites);
        $bolgelerTree = $this->buildTree($selectableData['bolgeler']);
        $ozelliklerTree = $this->buildTree($selectableData['ozellikler']);
        $selectableData['bolgeler_tree'] = $bolgelerTree;
        $selectableData['ozellikler'] = $ozelliklerTree;
        $selectedValues = $this->selectedValues($home, $sites);
        // Site-ozel ek alanlar (config homes_extra_fields); secili degilse bos liste.
        $siteId = max(1, (int) $this->request->query('site', 1));
        $selectableData['ek_alanlar'] = HomesExtraFields::definitions(
            $pdo,
            $this->app,
            HomesExtraFields::siteSuffix($this->app, $siteId)
        );
        // Ev kodu ayari (config homes_code): mode, format, sonrakiId (onizleme icin).
        $selectableData['evkodu'] = HomesCode::definition($pdo, $this->app);
        // Yeni ilanda bos aylik sezon olusturma (config homes_empty_seasons): enabled, nights.
        $selectableData['bos_sezon'] = HomesEmptySeasons::definition($this->app);
        // Sezon temizlik ucretinin adi (config reservation_mail.cleaning_label; ovillam 'Kisa Sureli K. Odemesi').
        $mailConfig = is_array($this->app['reservation_mail'] ?? null) ? $this->app['reservation_mail'] : [];
        $cleaningLabel = trim((string) ($mailConfig['cleaning_label'] ?? ''));
        $selectableData['temizlik_etiketi'] = $cleaningLabel !== '' ? $cleaningLabel : 'Temizlik Ücreti';
        // Havuz isitma fiyat tipi (config calculate_heating_price_is_weekly): true haftalik, false gecelik.
        // Ek Ucretler'de isitma bu tiple kaydedilir; hesap (Calculate) de ayni ayara gore gece basina boler.
        $selectableData['isitma_fiyat_tipi'] = !empty($this->app['calculate_heating_price_is_weekly']) ? 'haftalik' : 'gunluk';
        // Sunucunun tek dosya yukleme siniri (bayt); frontend fotograflari bunun altina kucultur.
        $selectableData['yukleme_siniri'] = UploadLimits::maxBytes();
        // Villa indirim turleri (config homes_discount_types): enabled, default, options [{value, label, payer, base}].
        $discountTypes = HomesDiscountTypes::definition($this->app);
        $selectableData['indirim_turu'] = $discountTypes['enabled'];
        $selectableData['indirim_turleri'] = $discountTypes;
        // Sahte indirim orani (config homes_fake_discount): acikken indirim eklerken sahte oran alani gosterilir.
        $selectableData['sahte_indirim'] = !empty($this->app['homes_fake_discount']);
        // Eksik ilan kaydi (config homes_save_incomplete): acikken Taslak yok, eksik alanlar onayla kaydedilir.
        $selectableData['eksik_kaydet'] = !empty($this->app['homes_save_incomplete']);
        // Bilgilendirme Kisisi (config homes_notify_person): acikken ilan detayinda Ev sahibi / Bakimci secimi gosterilir.
        $selectableData['bilgilendirme_kisisi'] = !empty($this->app['homes_notify_person']);
        // One cikan ozellikler (config homes_featured_features): acikken Ozellikler sekmesinde secim bolumu gosterilir.
        // Hic one cikan ozellik tanimli degilse (veya tablo yoksa) bolum gosterilmez.
        $selectableData['one_cikan_ozellikler_aktif'] = !empty($this->app['homes_featured_features'])
            && !empty($selectableData['onecikan_ozellikler']);

        $this->response->success([
            'fields' => $this->fields(),
            'selectable_data' => $selectableData,
            'selected_values' => $selectedValues,
            'emlak_tipi_baslik' => $this->firstValueFrom($home, ['emlak_tipi_baslik']),
            'arr' => $selectableData['arr'],
            'alt_kategoriler' => $selectableData['alt_kategoriler'],
            'tipler' => $selectableData['emlak_tipleri'],
            'kategoriler' => $selectableData['kategoriler'],
            'bolgeler' => $selectableData['bolgeler'],
            'bolgeler_tree' => $bolgelerTree,
            'ozellikler' => $selectableData['ozellikler'],
            'onecikan_ozellikler' => $selectableData['onecikan_ozellikler'],
            'kurallar' => $selectableData['kurallar'],
            'dahil_hizmetler' => $selectableData['dahil_hizmetler'],
            'ev_sahipleri' => $selectableData['ev_sahipleri'],
            'bakimcilar' => $selectableData['bakimcilar'],
            'yetkilifirmalar' => $selectableData['yetkilifirmalar'],
            'yetkili_firmalar' => $selectableData['yetkili_firmalar'],
            'on_odeme_yontemleri' => $selectableData['on_odeme_yontemleri'],
            'payment_types' => $selectableData['payment_types'],
            'odeme_tipleri' => $selectableData['payment_types'],
            'havuz_tipleri' => $selectableData['havuz_tipleri'],
            'oda_yatak_tipleri' => $selectableData['oda_yatak_tipleri'],
            'para_birimleri' => $selectableData['para_birimleri'],
            'mesafe_tipleri' => $selectableData['mesafe_tipleri'],
            'distance' => $selectableData['distance'],
            'mesafe_secenekleri' => $selectableData['mesafe_secenekleri'],
            'fiyat_tipleri' => $selectableData['fiyat_tipleri'],
            'ekstra_ucret_tipleri' => $selectableData['ekstra_ucret_tipleri'],
            'iptal_sartlari' => $selectableData['iptal_sartlari'],
            'ek_alanlar' => $selectableData['ek_alanlar'],
            'evkodu' => $selectableData['evkodu'],
            'bos_sezon' => $selectableData['bos_sezon'],
            'temizlik_etiketi' => $selectableData['temizlik_etiketi'],
            'isitma_fiyat_tipi' => $selectableData['isitma_fiyat_tipi'],
            'yukleme_siniri' => $selectableData['yukleme_siniri'],
            'indirim_turu' => $selectableData['indirim_turu'],
            'indirim_turleri' => $selectableData['indirim_turleri'],
            'sahte_indirim' => $selectableData['sahte_indirim'],
            'eksik_kaydet' => $selectableData['eksik_kaydet'],
            'bilgilendirme_kisisi' => $selectableData['bilgilendirme_kisisi'],
        ]);
    }




    /**
     * @return array<int,string>
     */
    private function requiredFields(string $mode): array
    {
        if ($mode === 'create') {
            return [
                'villaadi',
                'emlaktipi',
                'bolge',
            ];
        }

        return ['id'];
    }

    /**
     * @return array<int,array<string,mixed>>
     */
    private function fields(): array
    {
        return [
            $this->field('id', 'integer'),
            $this->field('site', 'integer'),
            $this->field('villaadi', 'string'),
            $this->field('kisaaciklama', 'string'),
            $this->field('emlaktipi', 'integer', 'emlak_tipleri'),
            $this->field('kategori', 'integer[]', 'kategoriler'),
            $this->field('kapasite', 'integer'),
            $this->field('yatakodasi', 'integer'),
            $this->field('yataksayisi', 'integer'),
            $this->field('banyo', 'integer'),
            $this->field('girissaati', 'string'),
            $this->field('cikissaati', 'string'),
            $this->field('iptalpolitikasi', 'integer', 'iptal_sartlari'),
            $this->field('iptal_politikasi', 'integer', 'iptal_sartlari'),
            $this->field('iptalsarti', 'string'),
            $this->field('bakimciadi', 'string', 'bakimcilar'),
            $this->field('bakimcitel', 'string'),
            $this->field('evsahibi', 'integer', 'ev_sahipleri'),
            $this->field('bilgilendirmekisisi', 'integer'),
            $this->field('whatsappgrupadi', 'string'),
            $this->field('yetkilifirma', 'string', 'yetkilifirmalar'),
            $this->field('ilannotlari', 'string'),
            $this->field('icerik', 'string'),
            $this->field('ozellikler', 'integer[]', 'ozellikler'),
            $this->field('onecikan', 'integer[]', 'onecikan_ozellikler'),
            $this->field('etiketler', 'string[]'),
            $this->field('kurallar', 'integer[]', 'kurallar'),
            $this->field('dahilhizmetler', 'integer[]', 'dahil_hizmetler'),
            $this->field('parabirimi', 'string', 'para_birimleri'),
            $this->field('depozitoorani', 'number'),
            $this->field('komisyonorani', 'number'),
            $this->field('hasar', 'number'),
            $this->field('hasarDepozitosu', 'number'),
            $this->field('temizlik', 'number'),
            $this->field('elektrik', 'number'),
            $this->field('elektrikSu', 'number'),
            $this->field('onodemeyontemi', 'integer', 'on_odeme_yontemleri'),
            $this->field('paymentType', 'string', 'payment_types'),
            $this->field('bolge', 'integer', 'bolgeler'),
            $this->field('n_bolge', 'integer', 'bolgeler'),
            $this->field('n_emlak_bolgesi', 'integer', 'bolgeler'),
            $this->field('enlem', 'string'),
            $this->field('boylam', 'string'),
            $this->field('mesafetipi', 'string', 'mesafe_tipleri'),
            $this->field('kapakresimler', 'string[]'),
            $this->field('videolar', 'string[]'),
            $this->field('ribbon', 'string'),
            $this->field('ribbon2', 'string'),
            $this->field('metabaslik', 'string'),
            $this->field('metakeywords', 'string'),
            $this->field('metaaciklama', 'string'),
            $this->field('slug', 'string'),
            $this->field('canonical', 'string'),
            $this->field('havuzlar', 'object[]', 'havuz_tipleri'),
            $this->field('odalar', 'object[]', 'oda_yatak_tipleri'),
            $this->field('sezonlar', 'object[]'),
            $this->field('ekstraucretler', 'object[]'),
            $this->field('indirimler', 'object[]'),
            $this->field('konumnotlari', 'object[]'),
            $this->field('mesafeler', 'object[]'),
        ];
    }

    /**
     * @return array<string,string>
     */
    private function field(string $name, string $type, string $optionsKey = ''): array
    {
        $field = [
            'name' => $name,
            'type' => $type,
        ];

        if ($optionsKey !== '') {
            $field['options_key'] = $optionsKey;
        }

        return $field;
    }

    /**
     * @return array<string,mixed>
     */
    private function selectableData(PDO $pdo, array $home, array $sites): array
    {
        $anaTipler = $this->fetchOptions(
            $pdo,
            "SELECT id, baslik AS title
             FROM tip
             WHERE cat = 0 AND aktif = 1
             ORDER BY baslik ASC"
        );
        $distanceOptions = $this->distanceOptions($pdo);
        $yetkiliFirmalar = $this->yetkiliFirmalar();

        return [
            'arr' => array_map(static function (array $row): array {
                return ['baslik' => $row['title'] ?? ''];
            }, $anaTipler),
            'emlak_tipleri' => $this->fetchOptions(
                $pdo,
                "SELECT id, baslik AS title, cat AS parent_id
                 FROM tip
                 WHERE aktif = 1 AND cat <> 0
                 ORDER BY cat ASC, siralama ASC, baslik ASC"
            ),
            'ana_tipler' => $anaTipler,
            'alt_kategoriler' => $this->tipKategorileri($pdo, $anaTipler, $home),
            'kategoriler' => $this->fetchOptions(
                $pdo,
                "SELECT id, baslik AS title, cat AS parent_id
                 FROM tip
                 WHERE aktif = 1
                 ORDER BY cat ASC, siralama ASC, baslik ASC"
            ),
            'bolgeler' => $this->fetchOptions(
                $pdo,
                "SELECT id, baslik AS title, cat AS parent_id
                 FROM destinations
                 WHERE aktif = 1
                 ORDER BY cat ASC, siralama ASC, baslik ASC"
            ),
            'ozellikler' => $this->fetchOptions(
                $pdo,
                "SELECT id, baslik AS title, cat AS parent_id
                 FROM ozellikler
                 ORDER BY cat ASC, siralama ASC, baslik ASC"
            ),
            // Pasifler de listelenir: kayitta secili ozellik adi id'ye bu listeden cevrilir (filtrelenirse secim bozulur).
            'onecikan_ozellikler' => $this->fetchOptions(
                $pdo,
                "SELECT id, baslik AS title
                 FROM oneCikanOzellikler
                 ORDER BY " . ((int) $pdo->query("SELECT CASE WHEN COL_LENGTH('dbo.oneCikanOzellikler', 'siralama') IS NULL THEN 0 ELSE 1 END")->fetchColumn() === 1
                    ? 'ISNULL(siralama, 2147483647) ASC, ' : '') . "baslik ASC"
            ),
            'kurallar' => $this->fetchOptions(
                $pdo,
                "SELECT id, baslik AS title
                 FROM kurallar
                 ORDER BY baslik ASC"
            ),
            'dahil_hizmetler' => $this->fetchOptions(
                $pdo,
                "SELECT id, baslik AS title
                 FROM dahilOlanlar
                 ORDER BY siralama ASC, baslik ASC"
            ),
            'ev_sahipleri' => $this->evSahipleri($pdo),
            'bakimcilar' => $this->bakimcilar($pdo),
            'yetkilifirmalar' => $yetkiliFirmalar,
            'yetkili_firmalar' => $yetkiliFirmalar,
            'on_odeme_yontemleri' => $this->fetchOptions(
                $pdo,
                "SELECT Id AS id, Title AS title
                 FROM Finance.FirstPaymentTypes
                 ORDER BY Title ASC"
            ),
            'payment_types' => [
                ['id' => 'default', 'title' => 'Normal'],
                ['id' => 'advance', 'title' => 'Ön Ödeme'],
                ['id' => 'all', 'title' => 'Tamamı'],
            ],
            'distance' => $distanceOptions,
            'mesafe_secenekleri' => $distanceOptions,
            'iptal_sartlari' => $this->iptalSartlari($pdo, $sites),
            // Sadece homes kolonlarina bagli sabit tipler (1 yuzme, 2 cocuk, 3 kapali); Tanimlamalar'dan
            // eklenen yeni tipler simdilik ilan detayinda secilemez (sadece tanimlamalarda listelenir).
            'havuz_tipleri' => $this->fetchOptions(
                $pdo,
                "SELECT id, baslik AS title
                 FROM dbo.havuztipitanimlari
                 WHERE id IN (1, 2, 3)
                 ORDER BY id ASC"
            ),
            'oda_yatak_tipleri' => $this->fetchOptions(
                $pdo,
                "SELECT id, baslik AS title, degerturu, degerleri, yatakmi
                 FROM yatak_tipleri
                 ORDER BY yatakmi ASC, baslik ASC"
            ),
            'para_birimleri' => [
                ['id' => 'tl', 'title' => 'TL'],
                ['id' => 'pound', 'title' => 'Pound'],
                ['id' => 'dolar', 'title' => 'Dolar'],
                ['id' => 'euro', 'title' => 'Euro'],
            ],
            'mesafe_tipleri' => [
                ['id' => 'arac', 'title' => 'Arac'],
                ['id' => 'yurume', 'title' => 'Yurume'],
            ],
            'fiyat_tipleri' => [
                ['id' => 'gunluk', 'title' => 'Gunluk'],
                ['id' => 'haftalik', 'title' => 'Haftalik'],
            ],
            'ekstra_ucret_tipleri' => $this->extraPaymentTypes($pdo),
        ];
    }

    /**
     * @return array<int,array<string,mixed>>
     */
    private function extraPaymentTypes(PDO $pdo): array
    {
        try {
            $rows = $this->fetchOptions(
                $pdo,
                "SELECT ExtraPaymentTypeId AS id,
                        Name AS title,
                        Code AS code,
                        HomeColumnBase AS home_column_base,
                        CAST(IsIncluded AS int) AS included,
                        CAST(IsIncluded AS int) AS is_included
                 FROM dbo.HomesExtraPaymentTypes
                 WHERE IsDeleted = 0
                 ORDER BY ExtraPaymentTypeId ASC"
            );
            if ($rows !== []) {
                // Isitmasi ekstra ucretlerde tutulan sitede isitma sezona bagli degildir: diger ek ucretler gibi
                // opsiyonel / zorunlu ve gecelik / konaklama boyu secilir
                if (\App\Support\HeatingExtra::enabled()) {
                    foreach ($rows as $key => $row) {
                        if (\App\Support\HeatingExtra::isType((string) ($row['code'] ?? ''), (string) ($row['home_column_base'] ?? ''))) {
                            $rows[$key]['home_column_base'] = '';
                        }
                    }
                }

                return $rows;
            }
        } catch (\PDOException $e) {
        }

        return [
            ['id' => 'hasar', 'title' => 'Hasar Depozitosu', 'code' => 'hasar', 'home_column_base' => 'hasar', 'included' => 0, 'is_included' => 0],
            ['id' => 'temizlik', 'title' => 'Temizlik', 'code' => 'temizlik', 'home_column_base' => 'temizlik', 'included' => 0, 'is_included' => 0],
            ['id' => 'elektrik', 'title' => 'Elektrik-Su', 'code' => 'elektrik', 'home_column_base' => 'elektrik', 'included' => 0, 'is_included' => 0],
        ];
    }

    /**
     * @return array<int,array<string,mixed>>
     */
    private function distanceOptions(PDO $pdo): array
    {
        return $this->fetchOptions(
            $pdo,
            "SELECT id, baslik AS title
             FROM mesafeler
             WHERE aktif = 1
             ORDER BY siralama ASC, baslik ASC"
        );
    }

    /**
     * @return array<int,array<string,mixed>>
     */
    private function iptalSartlari(PDO $pdo, array $sites): array
    {
        $items = [];
        foreach ($sites as $site) {
            $suffix = $this->safeDbTableSuffix((string) ($site['dbtable'] ?? ''));
            $siteId = (int) ($site['id'] ?? 0);
            $pageId = $this->cancellationPolicyPageId($siteId, $suffix);
            if ($pageId <= 0) {
                continue;
            }

            foreach ($this->fetchOptions(
                $pdo,
                "SELECT id, baslik AS title
                 FROM sayfalar{$suffix}
                 WHERE aktif = 1 AND id = {$pageId}
                 ORDER BY siralama ASC"
            ) as $row) {
                $row['site_id'] = $siteId;
                $row['dbtable'] = $suffix;
                $row['name'] = 'iptal_politikasi' . $suffix;
                $items[] = $row;
            }
        }

        return $items;
    }

    /**
     * @return array<int,array<string,mixed>>
     */
    private function bakimcilar(PDO $pdo): array
    {
        return $this->fetchOptions(
            $pdo,
            "SELECT
                    id,
                    bakimciAdi AS title,
                    bakimciAdi AS name,
                    bakimcitel AS phone,
                    bakimciAdres AS address,
                    bakimciEmail AS email,
                    homesId AS homes_id
             FROM dbo.bakimcilar
             WHERE bakimciAdi IS NOT NULL
               AND LTRIM(RTRIM(bakimciAdi)) <> ''
             ORDER BY bakimciAdi ASC"
        );
    }

    /**
     * Yetkili firmalar: sitenin panel API'sindeki Establishment::List (Kiralama Takvimi establishment/list, sayfa basina 200).
     * Adres/header'lar KiralamatakvimiController ile ayni ayarlardan gelir. homes.yetkilifirma firma adini
     * tuttugu icin secenek id'si de firma adidir. Hata olursa bos liste doner, ilan detayi yine acilir.
     *
     * @return array<int,array<string,string>>
     */
    private function yetkiliFirmalar(): array
    {
        $base = $this->panelApiUrl();
        if ($base === '') {
            return [];
        }

        $items = [];
        $seen = [];
        // Panel sayfa basina 200 kayit getirir; bos ya da yeni kayit getirmeyen sayfaya kadar devam edilir.
        for ($page = 1; $page <= 100; $page++) {
            $decoded = $this->panelPost($base . '/Establishment/List?page=' . $page, ['establishmentName' => '']);
            if ($decoded === null) {
                break;
            }

            $rows = $this->establishmentRows($decoded);
            if ($rows === []) {
                break;
            }

            $before = count($items);
            foreach ($rows as $row) {
                if (!is_array($row)) {
                    continue;
                }

                $name = trim((string) $this->rowValue($row, ['EstablishmentName', 'Name', 'Title']));
                if ($name === '' || isset($seen[$name])) {
                    continue;
                }

                $seen[$name] = true;
                $items[] = [
                    'id' => $name,
                    'title' => $name,
                    'name' => $name,
                    'establishmentId' => (string) $this->rowValue($row, ['EstablishmentId', 'Id']),
                    'phone' => (string) $this->rowValue($row, ['PhoneNumber', 'Phone', 'Telephone']),
                    'email' => (string) $this->rowValue($row, ['Email', 'Mail']),
                    'taxNumber' => (string) $this->rowValue($row, ['TaxNumber', 'TaxNo', 'VergiNo']),
                ];
            }

            // Son sayfa ya da sayfa parametresi dikkate alinmiyor (ayni kayitlar tekrar geliyor).
            if (count($rows) < 200 || count($items) === $before) {
                break;
            }
        }

        usort($items, function (array $a, array $b): int {
            return strcasecmp($a['name'], $b['name']);
        });

        return $items;
    }

    /**
     * Panel API'sine form POST'u; JSON degilse ya da ulasilamazsa null.
     *
     * @param array<string,string> $data
     * @return array<mixed>|null
     */
    private function panelPost(string $url, array $data)
    {
        if (!function_exists('curl_init')) {
            return null;
        }

        $headers = array_merge(
            ['Accept: application/json', 'Content-Type: application/x-www-form-urlencoded'],
            array_values((array) ($this->app['kiralamatakvimi_panel_api_headers'] ?? []))
        );

        $curl = curl_init($url);
        curl_setopt_array($curl, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => http_build_query($data),
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT => 15,
        ]);
        $raw = curl_exec($curl);
        curl_close($curl);

        if (!is_string($raw) || trim($raw) === '') {
            return null;
        }

        $decoded = json_decode($raw, true);

        return is_array($decoded) ? $decoded : null;
    }

    /**
     * Panel API koku: config 'kiralamatakvimi_panel_api_url', bossa sitenin config.php'sindeki URL sabiti.
     */
    private function panelApiUrl(): string
    {
        $url = trim((string) ($this->app['kiralamatakvimi_panel_api_url'] ?? ''));
        if ($url === '') {
            $url = defined('URL') ? trim((string) constant('URL')) : '';
            if ($url === '') {
                return '';
            }
            if (preg_match('#^https?://#i', $url) !== 1) {
                $url = 'https://' . $url;
            }
        }

        return rtrim($url, '/');
    }

    /**
     * Alan adini buyuk/kucuk harf duyarsiz okur (Kiralama Takvimi PascalCase ya da camelCase donebilir).
     *
     * @param array<string,mixed> $row
     * @param array<int,string> $keys
     * @return mixed
     */
    private function rowValue(array $row, array $keys)
    {
        $lower = array_change_key_case($row, CASE_LOWER);
        foreach ($keys as $key) {
            $value = $lower[strtolower($key)] ?? null;
            if (is_scalar($value) && trim((string) $value) !== '') {
                return $value;
            }
        }

        return '';
    }

    /**
     * @param array<mixed> $decoded
     * @return array<int,mixed>
     */
    private function establishmentRows(array $decoded): array
    {
        if ($this->isList($decoded)) {
            return $decoded;
        }

        $lower = array_change_key_case($decoded, CASE_LOWER);
        foreach (['data', 'items', 'result', 'results', 'list', 'records'] as $key) {
            if (isset($lower[$key]) && is_array($lower[$key])) {
                return $this->establishmentRows($lower[$key]);
            }
        }

        return [];
    }

    /**
     * @return array<int,array<string,mixed>>
     */
    private function evSahipleri(PDO $pdo): array
    {
        $owners = [[
            'id' => 1,
            'title' => 'Admin',
            'tokens' => 'Admin',
            'phone' => '',
            'profile_url' => 'profil.asp?id=1',
        ]];

        foreach ($this->fetchOptions(
            $pdo,
            "SELECT id,
                    LTRIM(RTRIM(ISNULL(ad, '') + ' ' + ISNULL(soyad, ''))) AS title,
                    LTRIM(RTRIM(ISNULL(ad, '') + ' ' + ISNULL(soyad, ''))) AS tokens,
                    tel AS phone
             FROM kullanici
             WHERE aktif = 1 AND yetki = 2 AND id <> 1
             ORDER BY ad ASC, soyad ASC"
        ) as $owner) {
            $owner['profile_url'] = 'profil.asp?id=' . (int) ($owner['id'] ?? 0);
            $owners[] = $owner;
        }

        return $owners;
    }

    private function cancellationPolicyPageId(int $siteId, string $suffix): int
    {
        $config = $this->app['homes_management_cancellation_policy_page_id'] ?? 4;
        if (!is_array($config)) {
            return is_numeric($config) ? (int) $config : 4;
        }

        $keys = [$siteId, (string) $siteId, $suffix];
        foreach ($keys as $key) {
            if (array_key_exists($key, $config) && is_numeric($config[$key])) {
                return (int) $config[$key];
            }
        }

        return 4;
    }

    /**
     * @return array<string,mixed>
     */
    private function home(PDO $pdo, int $id): array
    {
        if ($id <= 0) {
            return [];
        }

        try {
            $stmt = $pdo->prepare(
                "SELECT
                    homes.*,
                    (SELECT baslik FROM tip WHERE tip.id = homes.emlak_tipi) AS emlak_tipi_baslik
                 FROM homes
                 WHERE id = :id"
            );
            $stmt->bindValue(':id', $id, PDO::PARAM_INT);
            $stmt->execute();
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
        } catch (\PDOException $e) {
            return [];
        }

        return is_array($row) ? $row : [];
    }

    /**
     * @param array<int,array<string,mixed>> $parents
     * @param array<string,mixed> $home
     * @return array<int,array<int,array<string,mixed>>>
     */
    private function tipKategorileri(PDO $pdo, array $parents, array $home): array
    {
        $selectedIds = [];
        foreach ($this->intList((string) ($home['kategori'] ?? ''), ',') as $id) {
            $selectedIds[$id] = true;
        }

        $emlakTipi = (int) ($home['emlak_tipi'] ?? 0);
        if ($emlakTipi > 0) {
            $selectedIds[$emlakTipi] = true;
        }

        $rows = [];
        foreach ($parents as $parent) {
            $cat = (int) ($parent['id'] ?? 0);
            if ($cat <= 0) {
                continue;
            }

            $children = $this->fetchOptions(
                $pdo,
                "SELECT id, baslik AS title
                 FROM tip
                 WHERE cat = {$cat} AND aktif = 1
                 ORDER BY siralama ASC"
            );

            $rows[$cat] = array_map(function (array $row) use ($selectedIds): array {
                $id = (int) ($row['id'] ?? 0);

                return [
                    'id' => $id,
                    'baslik' => $row['title'] ?? '',
                    'selected' => isset($selectedIds[$id]),
                ];
            }, $children);
        }

        return $rows;
    }

    /**
     * @return array<int,array<string,mixed>>
     */
    private function fetchSites(PDO $pdo): array
    {
        try {
            $sites = $this->fetchOptions(
                $pdo,
                'SELECT id, site AS title, kisa, dbtable FROM sites ORDER BY id ASC'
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
                    'title' => $site['site'] ?? ('Site ' . (int) $id),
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
            'title' => 'Site 1',
            'kisa' => '',
            'dbtable' => '',
        ]];
    }

    /**
     * @return array<int,array<string,mixed>>
     */
    private function fetchOptions(PDO $pdo, string $sql): array
    {
        try {
            $rows = $pdo->query($sql)->fetchAll(PDO::FETCH_ASSOC);
        } catch (\PDOException $e) {
            return [];
        }

        return array_map(function (array $row): array {
            $item = [];
            foreach ($row as $key => $value) {
                if (($key === 'id' || $key === 'parent_id') && is_numeric($value) && preg_match('/^-?\d+$/', (string) $value) === 1) {
                    $item[$key] = (int) $value;
                    continue;
                }

                $item[$key] = $value === null ? '' : $value;
            }

            return $item;
        }, $rows);
    }

    /**
     * @param array<int,array<string,mixed>> $rows
     * @return array<int,array<string,mixed>>
     */
    private function buildTree(array $rows): array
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
            $parentId = (int) ($item['parent_id'] ?? 0);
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
     * @return array<string,mixed>
     */
    private function selectedValues(array $row, array $sites): array
    {
        if ($row === []) {
            return [];
        }

        $iptalPolitikalari = [];
        foreach ($sites as $site) {
            $siteId = (int) ($site['id'] ?? 0);
            if ($siteId <= 0) {
                continue;
            }

            $suffix = $this->safeDbTableSuffix((string) ($site['dbtable'] ?? ''));
            $column = 'iptal_politikasi' . $suffix;
            $value = $row[$column] ?? '';

            $iptalPolitikalari[] = [
                'site_id' => $siteId,
                'site' => $site['title'] ?? '',
                'kisa' => $site['kisa'] ?? '',
                'dbtable' => $suffix,
                'name' => $column,
                'value' => is_numeric($value) ? (int) $value : 0,
            ];
        }

        return [
            'emlaktipi' => (int) ($row['emlak_tipi'] ?? 0),
            'kategori' => $this->intList((string) ($row['kategori'] ?? ''), ','),
            'bolge' => (int) ($row['emlak_bolgesi'] ?? 0),
            'n_bolge' => (int) ($row['n_emlak_bolgesi'] ?? 0),
            'n_emlak_bolgesi' => (int) ($row['n_emlak_bolgesi'] ?? 0),
            'ozellikler' => $this->intList((string) ($row['ozellikler'] ?? ''), '#'),
            'onecikan' => $this->intList((string) ($row['onecikan'] ?? ''), ','),
            'etiketler' => $this->filledValues($row, ['ribbon', 'ribbon2']),
            'kurallar' => $this->intList((string) ($row['kurallar'] ?? ''), ','),
            'dahilhizmetler' => $this->intList((string) ($row['fiyata_dahil'] ?? ''), '#'),
            'parabirimi' => $this->currencyCode($row['doviz'] ?? ''),
            'hasar' => $this->numericValue($this->firstValueFrom($row, ['hasar'])),
            'temizlik' => $this->numericValue($this->firstValueFrom($row, ['temizlik'])),
            'elektrik' => $this->numericValue($this->firstValueFrom($row, ['elektrik'])),
            'sabitEkstraUcretler' => [
                'hasarDepozitosu' => $this->numericValue($this->firstValueFrom($row, ['hasar'])),
                'temizlik' => $this->numericValue($this->firstValueFrom($row, ['temizlik'])),
                'elektrikSu' => $this->numericValue($this->firstValueFrom($row, ['elektrik'])),
            ],
            'onodemeyontemi' => (int) ($row['FirstPaymentTypeId'] ?? 0),
            'paymentType' => $this->paymentType($row['paymentType'] ?? ''),
            'evsahibi' => (int) ($row['evsahibi'] ?? 0),
            'yetkilifirma' => $this->firstValueFrom($row, ['yetkilifirma']),
            'iptalpolitikasi' => (int) ($row['iptal_politikasi'] ?? 0),
            'iptal_politikalari' => $iptalPolitikalari,
        ];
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
            $value = trim((string) ($row[$key] ?? ''));
            if ($value !== '') {
                $values[] = $value;
            }
        }

        return $values;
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
     * @param mixed $value
     * @return int|float|string
     */
    private function numericValue($value)
    {
        $value = trim((string) $value);
        if ($value === '') {
            return '';
        }

        return is_numeric($value) ? 0 + $value : $value;
    }

    private function safeDbTableSuffix(string $suffix): string
    {
        if ($suffix === '' || preg_match('/^_[A-Za-z0-9]+$/', $suffix) === 1) {
            return $suffix;
        }

        return '';
    }

    /**
     * @return array<int,int>
     */
    private function intList(string $value, string $delimiter): array
    {
        $items = [];
        foreach (explode($delimiter, $value) as $part) {
            $part = trim($part);
            if (is_numeric($part) && (int) $part > 0) {
                $items[] = (int) $part;
            }
        }

        return array_values(array_unique($items));
    }

    /**
     * @param array<mixed> $value
     */
    private function isList(array $value): bool
    {
        return array_keys($value) === range(0, count($value) - 1);
    }

    /**
     * @param mixed $value
     */
    private function currencyCode($value): string
    {
        $currency = strtolower(trim((string) $value));

        switch ($currency) {
            case 'tl':
            case 'try':
                return 'tl';
            case 'dolar':
            case 'usd':
                return 'dolar';
            case 'euro':
            case 'eur':
                return 'euro';
            case 'pound':
            case 'gbp':
                return 'pound';
            default:
                return $currency;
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

}
