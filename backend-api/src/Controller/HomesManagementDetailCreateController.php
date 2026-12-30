<?php

declare(strict_types=1);

namespace App\Controller;

use App\Core\HttpException;
use App\Support\HomesBelge;
use App\Support\HomesCode;
use App\Support\HomesEmptySeasons;
use App\Support\HomesExtraFields;
use PDO;
use PDOStatement;

/*
 * Homes management detail create resource.
 * HomesManagementDetailUpdateController ile ayni payload yapisini kullanarak yeni emlak olusturur.
 */
final class HomesManagementDetailCreateController extends Controller
{
    use HomesBelge;

    /**
     * Yeni emlak olusturur.
     *
     * @Post
     */
    public function index(): void
    {
        $payload = $this->payload();
        $updates = $this->homesUpdates($payload);
        $mesafeler = $this->mesafelerPayload($payload);
        $hasBakimciContactPayload = $this->hasBakimciContactPayload($payload);
        $belge = $this->belgePayload($payload);

        if ($updates === [] && $mesafeler === [] && !$hasBakimciContactPayload
            && !HomesExtraFields::hasRelationPayload($this->app, $payload)
            && !array_key_exists('bos_sezon_yili', $payload)
        ) {
            throw new HttpException('Olusturulacak emlak alani bulunamadi.', 'VALIDATION', 422);
        }

        $pdo = $this->db->pdo();

        $pdo->beginTransaction();
        try {
            $insertResult = $this->insertHome($pdo, $updates, $payload);
            $id = $insertResult['id'];
            $mesafelerResult = $this->updateMesafeler($pdo, $id, $mesafeler);
            // Ek iliski alanlari (config homes_extra_fields; orn. takvim kurallari -> rulesHomes).
            $ekIliskiResult = HomesExtraFields::saveRelations($pdo, $this->app, $id, $payload);
            // Otomatik ev kodu (config homes_code mode auto; evkodu bossa).
            // Bos aylik sezonlar (config homes_empty_seasons; payload bos_sezon_yili / bos_sezon_baslangic_ay).
            $emptySeasonResult = HomesEmptySeasons::apply($pdo, $this->app, $id, $payload);
            $autoCode = HomesCode::applyAuto($pdo, $this->app, $id, $payload, true);
            $bakimciAssignmentResult = $this->safeSyncBakimciAssignment($pdo, $id, $updates);
            $bakimciResult = $this->safeUpdateBakimciContact($pdo, $id, $payload);
            // Belge bilgileri (kanun7464). Yazilmazsa ekran ilk kayittan sonra belge no'yu bos yukler ve sonraki kayitta siler.
            $belgeResult = $belge !== null
                ? $this->upsertBelge($pdo, $id, $belge)
                : ['updated' => 0, 'skipped' => []];
            $pdo->commit();
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }

            throw new HttpException('Emlak olusturulamadi.', 'DB_CREATE_FAILED', 500, $e);
        }

        \App\Support\HomesCompletion::refresh($pdo, (int) $id, $this->app);

        $this->response->success([
            'id' => $id,
            'created' => true,
            // Otomatik verilen ev kodu (verilmediyse null).
            'evkodu' => $autoCode,
            'inserted_columns' => $insertResult['inserted_columns'],
            'skipped_columns' => $insertResult['skipped_columns'],
            'updated_related_sections' => [
                'mesafeler' => $mesafelerResult['updated'],
                'ek_iliskiler' => $ekIliskiResult['updated'],
                'evkodu' => $autoCode !== null ? 1 : 0,
                'bos_sezonlar' => $emptySeasonResult['created'],
                'bakimci_assignment' => $bakimciAssignmentResult['updated'],
                'bakimci' => $bakimciResult['updated'],
                'belge' => $belgeResult['updated'],
            ],
            'skipped_related_rows' => array_merge(
                $mesafelerResult['skipped'],
                $ekIliskiResult['skipped'],
                $emptySeasonResult['skipped'],
                $bakimciAssignmentResult['skipped'],
                $bakimciResult['skipped'],
                $belgeResult['skipped']
            ),
            'skipped_related_sections' => $this->skippedRelatedSections($payload),
        ], 201);
    }
    /**
     * @param array<string,mixed> $updates
     * @return array{updated:int,skipped:array<int,array<string,string>>}
     */
    private function safeSyncBakimciAssignment(PDO $pdo, int $homeId, array $updates): array
    {
        try {
            return $this->syncBakimciAssignment($pdo, $homeId, $updates);
        } catch (\Throwable $e) {
            return [
                'updated' => 0,
                'skipped' => [[
                    'section' => 'bakimci_assignment',
                    'reason' => 'Bakimci eslestirme atlandi: ' . $e->getMessage(),
                ]],
            ];
        }
    }

    /**
     * @param array<string,mixed> $payload
     * @return array{updated:int,skipped:array<int,array<string,string>>}
     */
    private function safeUpdateBakimciContact(PDO $pdo, int $homeId, array $payload): array
    {
        try {
            return $this->updateBakimciContact($pdo, $homeId, $payload);
        } catch (\Throwable $e) {
            return [
                'updated' => 0,
                'skipped' => [[
                    'section' => 'bakimci',
                    'reason' => 'Bakimci iletisim guncelleme atlandi: ' . $e->getMessage(),
                ]],
            ];
        }
    }

    /**
     * Query parametreleri JSON body'nin uzerine yazar.
     *
     * @return array<string,mixed>
     */
    private function payload(): array
    {
        return array_merge($this->request->json(), $_GET);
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
     * Bilgilendirme Kisisi degeri: "bakimci"/"1" -> 1, diger her sey (ev sahibi, bos) -> 0.
     *
     * @param mixed $value
     */
    private function notifyPersonDbValue($value): string
    {
        $value = strtolower(trim((string) $value));

        return in_array($value, ['1', 'bakimci', 'bakımcı', 'caretaker'], true) ? '1' : '0';
    }

    /**
     * @param array<string,mixed> $payload
     * @return array<string,mixed>
     */
    private function homesUpdates(array $payload): array
    {
        $updates = [];
        $map = [
            'villaadi' => 'baslik',
            'kisaaciklama' => 'kisa_icerik',
            'emlaktipi' => 'emlak_tipi',
            'kapasite' => 'kisi',
            'yatakodasi' => 'yatak_odasi',
            'yataksayisi' => 'yatak_sayisi',
            'banyo' => 'banyo',
            'girissaati' => 'giris_saat',
            'cikissaati' => 'cikis_saat',
            // Iptal sarti / politikasi (ozel_sartlar, iptal_politikasi) yeni ekrandan yazilmiyor (kaldirildi).
            'bakimciadi' => 'bakimciad',
            'bakimcitel' => 'bakimcitel',
            'evsahibi' => 'evsahibi',
            // Bilgilendirme Kisisi: 0 = Ev sahibi (varsayilan), 1 = Bakimci (kolon yoksa atlanir).
            'bilgilendirmekisisi' => 'bilgilendirme_kisisi',
            'whatsappgrupadi' => $this->whatsappColumn() ?? 'whatsapp_grup',
            'yetkilifirma' => 'yetkilifirma',
            // Ilan notu: panel homes.not kullaniyor (not2'yi hicbir panel formu doldurmuyor).
            'ilannotlari' => 'not',
            'icerik' => 'icerik',
            'parabirimi' => 'doviz',
            'depozitoorani' => 'depozito',
            'komisyonorani' => 'kazancorani',
            'onodemeyontemi' => 'FirstPaymentTypeId',
            'paymentType' => 'paymentType',
            'payment_type' => 'paymentType',
            'template' => 'template',
            'ingilizce_taslak' => 'template',
            'ingilizceTaslak' => 'template',
            'englishDraft' => 'template',
            'bolge' => 'emlak_bolgesi',
            'n_bolge' => 'n_emlak_bolgesi',
            'n_emlak_bolgesi' => 'n_emlak_bolgesi',
            'enlem' => 'enlem',
            'boylam' => 'boylam',
            'mesafetipi' => 'mesafe_cetvelitipi',
            'metabaslik' => 'title',
            'metakeywords' => 'keywords',
            'metaaciklama' => 'description',
            'slug' => 'url',
            'canonical' => 'canonical',
            'genelBilgiler.temelBilgiler.villa_adi' => 'baslik',
            'genelBilgiler.temelBilgiler.kisa_aciklama' => 'kisa_icerik',
            'genelBilgiler.temelBilgiler.emlak_tipi_id' => 'emlak_tipi',
            'genelBilgiler.villaDetaylari.kapasite' => 'kisi',
            'genelBilgiler.villaDetaylari.yatak_odasi_sayisi' => 'yatak_odasi',
            'genelBilgiler.villaDetaylari.yatak_sayisi' => 'yatak_sayisi',
            'genelBilgiler.villaDetaylari.banyo_sayisi' => 'banyo',
            'genelBilgiler.konaklamaKurallari.giris_saati' => 'giris_saat',
            'genelBilgiler.konaklamaKurallari.cikis_saati' => 'cikis_saat',
            'genelBilgiler.iletisimBilgileri.bakimciBilgisi.ad_soyad' => 'bakimciad',
            'genelBilgiler.iletisimBilgileri.bakimciBilgisi.telefon' => 'bakimcitel',
            'genelBilgiler.iletisimBilgileri.evSahibiBilgisi.id' => 'evsahibi',
            'genelBilgiler.iletisimBilgileri.bilgilendirme_kisisi' => 'bilgilendirme_kisisi',
            'genelBilgiler.iletisimBilgileri.whatsapp_grup_adi' => $this->whatsappColumn() ?? 'whatsapp_grup',
            'genelBilgiler.iletisimBilgileri.yetkili_firma_adi' => 'yetkilifirma',
            'genelBilgiler.yoneticiBilgileri.ilan_notlari' => 'not',
            'genelBilgiler.detayliAciklama.icerik' => 'icerik',
            'fiyatlandirmaVeKurallar.para_birimi' => 'doviz',
            'fiyatlandirmaVeKurallar.odemeAyarlari.depozito.oran' => 'depozito',
            'fiyatlandirmaVeKurallar.odemeAyarlari.komisyonOrani' => 'kazancorani',
            'fiyatlandirmaVeKurallar.odemeAyarlari.onOdemeYontemiId' => 'FirstPaymentTypeId',
            'fiyatlandirmaVeKurallar.odemeAyarlari.paymentType' => 'paymentType',
            'fiyatlandirmaVeKurallar.odemeAyarlari.odemeTipi' => 'paymentType',
            'konumBilgileri.mahalle_id' => 'emlak_bolgesi',
            'konumBilgileri.n_mahalle_id' => 'n_emlak_bolgesi',
            'konumBilgileri.n_emlak_bolgesi' => 'n_emlak_bolgesi',
            'konumBilgileri.enlem' => 'enlem',
            'konumBilgileri.boylam' => 'boylam',
            'konumBilgileri.mesafeHesaplamaTipi' => 'mesafe_cetvelitipi',
            'seoBilgileri.metaBaslik' => 'title',
            'seoBilgileri.metaAnahtarKelimeler' => 'keywords',
            'seoBilgileri.metaAciklama' => 'description',
            'seoBilgileri.slug' => 'url',
            'seoBilgileri.canonical' => 'canonical',
        ];

        foreach ($map as $path => $column) {
            if (!$this->hasPath($payload, $path)) {
                continue;
            }

            $value = $this->normalizeScalar($this->getPath($payload, $path));
            // Ev sahibi secilmediyse panel gibi Admin (0) yazilir; NULL kalinca panelde sorun cikiyordu.
            if ($column === 'evsahibi' && ($value === '' || $value === null)) {
                $value = '0';
            }
            if ($column === 'bilgilendirme_kisisi') {
                $value = $this->notifyPersonDbValue($value);
            }
            $updates[$column] = $column === 'doviz' ? $this->currencyDbValue($value) : $value;
        }

        foreach ([
                     'bolge' => 'emlak_bolgesi',
                     'n_bolge' => 'n_emlak_bolgesi',
                     'n_emlak_bolgesi' => 'n_emlak_bolgesi',
                 ] as $path => $column) {
            if (!$this->hasPath($payload, $path)) {
                continue;
            }

            $updates[$column] = $this->normalizeScalar($this->getPath($payload, $path));
        }

        // Yeni villada ev sahibi hic gonderilmediyse de Admin (0) (panel varsayilani; NULL panelde sorun cikariyor)
        if (!array_key_exists('evsahibi', $updates)) {
            $updates['evsahibi'] = '0';
        }

        if (array_key_exists('emlak_bolgesi', $updates) && !array_key_exists('n_emlak_bolgesi', $updates)) {
            $updates['n_emlak_bolgesi'] = $updates['emlak_bolgesi'];
        }

        foreach ($payload as $key => $value) {
            if (
                !is_string($key)
                || preg_match('/^(?:hasar|temizlik|elektrik)_[A-Za-z0-9]+$/', $key) !== 1
            ) {
                continue;
            }

            $updates[$key] = $this->normalizeScalar($value);
        }

        $this->addSiteExtraFeeUpdates($updates, $payload);

        $this->addListUpdate($updates, $payload, 'kategori', 'kategori', $this->homesKategoriSeparator());
        $this->addListUpdate($updates, $payload, 'ozellikler', 'ozellikler', '#');
        $this->addListUpdate($updates, $payload, 'onecikan', 'onecikan', ',');
        $this->addListUpdate($updates, $payload, 'kurallar', 'kurallar', ',');
        $this->addListUpdate($updates, $payload, 'dahilhizmetler', 'fiyata_dahil', '#');
        $this->addListUpdate($updates, $payload, 'genelBilgiler.temelBilgiler.kategori_ids', 'kategori', $this->homesKategoriSeparator());
        $this->addListUpdate($updates, $payload, 'ozelliklerVeOlanaklar.seciliOzellikIds', 'ozellikler', '#');
        $this->addListUpdate($updates, $payload, 'ozelliklerVeOlanaklar.oneCikanOzellikIds', 'onecikan', ',');
        $this->addListUpdate($updates, $payload, 'ozelliklerVeOlanaklar.evKurallariIds', 'kurallar', ',');
        $this->addListUpdate($updates, $payload, 'ozelliklerVeOlanaklar.dahilHizmetIds', 'fiyata_dahil', '#');

        if ($this->hasPath($payload, 'etiketler')) {
            $labels = $this->normalizeStringList($this->getPath($payload, 'etiketler'));
            $updates['ribbon'] = isset($labels[0]) ? $labels[0] : '';
            $updates['ribbon2'] = isset($labels[1]) ? $labels[1] : '';
        }

        if ($this->hasPath($payload, 'ozelliklerVeOlanaklar.oneCikanEtiketler')) {
            $labels = $this->getPath($payload, 'ozelliklerVeOlanaklar.oneCikanEtiketler');
            if (is_array($labels)) {
                $updates['ribbon'] = isset($labels[0]) ? $this->normalizeScalar($labels[0]) : '';
                $updates['ribbon2'] = isset($labels[1]) ? $this->normalizeScalar($labels[1]) : '';
            }
        }

        foreach (['ribbon', 'ribbon2'] as $column) {
            if ($this->hasPath($payload, $column)) {
                $updates[$column] = $this->normalizeScalar($this->getPath($payload, $column));
            }
        }

        if ($this->hasPath($payload, 'videolar')) {
            $updates['video'] = implode(',', $this->normalizeStringList($this->getPath($payload, 'videolar')));
        }

        if ($this->hasPath($payload, 'medyaBilgileri.videolar')) {
            $videos = $this->getPath($payload, 'medyaBilgileri.videolar');
            if (is_array($videos)) {
                $updates['video'] = implode(',', array_values(array_filter(array_map([$this, 'normalizeScalar'], $videos))));
            }
        }

        if ($this->hasPath($payload, 'kapakresimler')) {
            // Kapak sayisi config'e gore (homes_two_cover_images kapaliysa 1).
            $updates['resim'] = implode(',', array_slice($this->normalizeImageNames($this->getPath($payload, 'kapakresimler')), 0, $this->coverLimit()));
        }

        if ($this->hasPath($payload, 'medyaBilgileri.resimler')) {
            $coverImages = $this->coverImageNames($this->getPath($payload, 'medyaBilgileri.resimler'));
            if ($coverImages !== null) {
                $updates['resim'] = implode(',', array_slice($coverImages, 0, $this->coverLimit()));
            }
        }

        // Ev kodu (config homes_code; mod off degilse payload "evkodu").
        foreach (HomesCode::updates($this->app, $payload) as $column => $value) {
            $updates[$column] = $value;
        }
        // homes_code target baslik: villa adi homes.villaadi'ye de yazilir (baslik kayittan sonra koda cevrilir).
        $updates = HomesCode::adjustUpdates($this->db->pdo(), $this->app, $updates);

        // Konum notu: istekteki sitenin homes.konum_not{sonek} kolonu.
        if ($this->hasPath($payload, 'konumnotu')) {
            $updates['konum_not' . $this->configuredSiteSuffix($this->siteId($payload))] = $this->normalizeScalar($this->getPath($payload, 'konumnotu'));
        }

        // Site-ozel ek alanlar (config homes_extra_fields): payload "ek_{anahtar}" -> homes kolonu.
        foreach (HomesExtraFields::updates(
            $this->app,
            $payload,
            HomesExtraFields::siteSuffix($this->app, $this->siteId($payload))
        ) as $column => $value) {
            $updates[$column] = $value;
        }

        // Config homes_belge_no_homes: belge no kanun7464'e ek olarak homes.gavelBelgeNo'ya da yazilir (kolon yoksa insertHome atlar).
        if (!empty($this->app['homes_belge_no_homes']) && array_key_exists('gavelbelgeno', $payload)) {
            $updates['gavelBelgeNo'] = $this->normalizeScalar($payload['gavelbelgeno']);
        }

        return $updates;
    }

    /**
     * @param array<string,mixed> $updates
     * @param array<string,mixed> $payload
     */
    private function addSiteExtraFeeUpdates(array &$updates, array $payload): void
    {
        $suffix = $this->configuredSiteSuffix($this->siteId($payload));
        $fields = [
            'hasar' => [
                'hasar',
                'hasarDepozitosu',
                'fiyatlandirmaVeKurallar.sabitEkstraUcretler.hasarDepozitosu',
                'fiyatlandirmaVeKurallar.ekstraUcretler.hasarDepozitosu',
            ],
            'temizlik' => [
                'temizlik',
                'fiyatlandirmaVeKurallar.sabitEkstraUcretler.temizlik',
                'fiyatlandirmaVeKurallar.ekstraUcretler.temizlik',
            ],
            'elektrik' => [
                'elektrik',
                'elektrikSu',
                'fiyatlandirmaVeKurallar.sabitEkstraUcretler.elektrikSu',
                'fiyatlandirmaVeKurallar.ekstraUcretler.elektrikSu',
            ],
        ];

        foreach ($fields as $columnBase => $paths) {
            foreach ($paths as $path) {
                if (!$this->hasPath($payload, $path)) {
                    continue;
                }

                $updates[$columnBase . $suffix] = $this->normalizeScalar($this->getPath($payload, $path));
                break;
            }
        }
    }

    /**
     * @param array<string,mixed> $updates
     * @param array<string,mixed> $payload
     */
    private function addListUpdate(array &$updates, array $payload, string $path, string $column, string $delimiter): void
    {
        if (!$this->hasPath($payload, $path)) {
            return;
        }

        $value = $this->getPath($payload, $path);
        $value = $this->normalizeListValue($value);

        $ids = [];
        foreach ($value as $id) {
            if (is_numeric($id) && (int) $id > 0) {
                $ids[] = (string) (int) $id;
            }
        }

        $updates[$column] = implode($delimiter, array_values(array_unique($ids)));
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
     * @param mixed $value
     * @return array<int,string>
     */
    private function normalizeStringList($value): array
    {
        $items = $this->normalizeListValue($value);
        $strings = [];

        foreach ($items as $item) {
            $item = $this->normalizeScalar($item);
            if ($item !== '') {
                $strings[] = (string) $item;
            }
        }

        return $strings;
    }

    // Secilebilecek kapak sayisi: config homes_two_cover_images aciksa sinirsiz, degilse 1.
    private function coverLimit(): int
    {
        return !empty($this->app['homes_two_cover_images']) ? PHP_INT_MAX : 1;
    }

    /**
     * @param mixed $images
     * @return array<int,string>|null
     */
    private function coverImageNames($images)
    {
        if (!is_array($images)) {
            return null;
        }

        $covers = [];
        foreach ($images as $image) {
            if (!is_array($image) || empty($image['kapak'])) {
                continue;
            }

            $filename = $this->imageName($image['fileName'] ?? $image['filename'] ?? $image['url'] ?? '');
            if ($filename !== '') {
                $covers[] = $filename;
            }
        }

        return $covers;
    }

    /**
     * @param mixed $value
     * @return array<int,string>
     */
    private function normalizeImageNames($value): array
    {
        $names = [];
        foreach ($this->normalizeStringList($value) as $item) {
            $name = $this->imageName($item);
            if ($name !== '') {
                $names[] = $name;
            }
        }

        return array_values(array_unique($names));
    }

    /**
     * @param mixed $value
     */
    private function imageName($value): string
    {
        $value = trim((string) $value);
        if ($value === '') {
            return '';
        }

        $path = parse_url($value, PHP_URL_PATH);
        if (is_string($path) && $path !== '') {
            $value = $path;
        }

        $value = str_replace('\\', '/', $value);

        return basename($value);
    }

    /**
     * @param array<string,mixed> $payload
     * @return array{updated:int,skipped:array<int,array<string,string>>}
     */
    private function updateBakimciContact(PDO $pdo, int $homeId, array $payload): array
    {
        $addressValue = $this->firstExistingPath($payload, [
            'bakimciAdres',
            'bakimciadres',
            'address',
            'adres',
            'genelBilgiler.iletisimBilgileri.bakimciBilgisi.adres',
            'genelBilgiler.iletisimBilgileri.bakimciBilgisi.address',
        ]);
        $emailValue = $this->firstExistingPath($payload, [
            'bakimciEmail',
            'bakimciemail',
            'email',
            'eposta',
            'genelBilgiler.iletisimBilgileri.bakimciBilgisi.eposta',
            'genelBilgiler.iletisimBilgileri.bakimciBilgisi.email',
        ]);

        if (!$addressValue['exists'] && !$emailValue['exists']) {
            return ['updated' => 0, 'skipped' => []];
        }

        $skipped = [];
        if (!$this->tableExists($pdo, 'dbo', 'bakimcilar')) {
            return [
                'updated' => 0,
                'skipped' => [[
                    'section' => 'bakimci',
                    'reason' => 'bakimcilar tablosu bulunamadi.',
                ]],
            ];
        }

        $home = $this->fetchHomeCaretaker($pdo, $homeId);
        $phone = $this->normalizePhone($this->firstNonEmptyPayloadValue($payload, [
            'bakimcitel',
            'genelBilgiler.iletisimBilgileri.bakimciBilgisi.telefon',
        ], $home['bakimcitel'] ?? ''));

        if ($phone === '') {
            return [
                'updated' => 0,
                'skipped' => [[
                    'section' => 'bakimci',
                    'reason' => 'Bakimci telefonu bulunamadigi icin adres/e-posta eslestirilemedi.',
                ]],
            ];
        }

        $set = [];
        $params = [
            ':homeId' => $homeId,
            ':phone' => $phone,
        ];

        if ($addressValue['exists']) {
            $set[] = 'bakimciAdres = :bakimciAdres';
            $params[':bakimciAdres'] = $this->normalizeScalar($addressValue['value']);
        }

        if ($emailValue['exists']) {
            $set[] = 'bakimciEmail = :bakimciEmail';
            $params[':bakimciEmail'] = $this->normalizeScalar($emailValue['value']);
        }

        if ($set === []) {
            return ['updated' => 0, 'skipped' => $skipped];
        }

        $stmt = $pdo->prepare(
            ";WITH MatchedBakimci AS
             (
                SELECT TOP 1 id
                FROM dbo.bakimcilar
                CROSS APPLY
                (
                    SELECT NULLIF(
                        REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(
                            LTRIM(RTRIM(CONVERT(varchar(50), bakimcitel))),
                            '+', ''), ' ', ''), '(', ''), ')', ''), '-', ''), '.', ''), '/', ''), ',', ''), CHAR(9), ''), CHAR(10), ''), CHAR(13), ''),
                        ''
                    ) AS cleanTel
                ) p
                CROSS APPLY
                (
                    SELECT NULLIF(
                        CASE
                            WHEN LEFT(p.cleanTel, 4) = '0090' AND LEN(p.cleanTel) = 14 THEN '90' + SUBSTRING(p.cleanTel, 5, 10)
                            WHEN LEFT(p.cleanTel, 2) = '90' AND LEN(p.cleanTel) = 12 THEN p.cleanTel
                            WHEN LEFT(p.cleanTel, 1) = '0' AND LEN(p.cleanTel) = 11 THEN '90' + SUBSTRING(p.cleanTel, 2, 10)
                            WHEN LEN(p.cleanTel) = 10 THEN '90' + p.cleanTel
                            ELSE p.cleanTel
                        END,
                        ''
                    ) AS normalizedTel
                ) n
                WHERE homesId = :homeId
                  AND n.normalizedTel = :phone
                ORDER BY id ASC
             )
             UPDATE b
             SET " . implode(', ', $set) . "
             FROM dbo.bakimcilar b
             INNER JOIN MatchedBakimci m ON m.id = b.id"
        );

        foreach ($params as $key => $value) {
            $stmt->bindValue($key, $value, is_int($value) ? PDO::PARAM_INT : PDO::PARAM_STR);
        }
        $stmt->execute();

        if ($stmt->rowCount() === 0) {
            $skipped[] = [
                'section' => 'bakimci',
                'reason' => 'homesId ve telefon ile eslesen bakimci bulunamadi.',
            ];
        }

        return ['updated' => $stmt->rowCount(), 'skipped' => $skipped];
    }

    /**
     * @return array<string,string>
     */
    private function fetchHomeCaretaker(PDO $pdo, int $homeId): array
    {
        $stmt = $pdo->prepare('SELECT bakimciad, bakimcitel FROM homes WHERE id = :id');
        $stmt->bindValue(':id', $homeId, PDO::PARAM_INT);
        $stmt->execute();
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            return [];
        }

        return [
            'bakimciad' => (string) ($row['bakimciad'] ?? ''),
            'bakimcitel' => (string) ($row['bakimcitel'] ?? ''),
        ];
    }

    /**
     * @param array<string,mixed> $updates
     * @return array{updated:int,skipped:array<int,array<string,string>>}
     */
    private function syncBakimciAssignment(PDO $pdo, int $homeId, array $updates): array
    {
        if (!array_key_exists('bakimciad', $updates) && !array_key_exists('bakimcitel', $updates)) {
            return ['updated' => 0, 'skipped' => []];
        }

        if (!$this->tableExists($pdo, 'dbo', 'bakimcilar')) {
            return [
                'updated' => 0,
                'skipped' => [[
                    'section' => 'bakimci_assignment',
                    'reason' => 'bakimcilar tablosu bulunamadi.',
                ]],
            ];
        }

        $home = $this->fetchHomeCaretaker($pdo, $homeId);
        $name = $this->cleanBakimciName((string) ($home['bakimciad'] ?? ''));
        $phone = $this->normalizePhone((string) ($home['bakimcitel'] ?? ''));

        if ($name === '' || !$this->hasLetter($name) || $phone === '') {
            return [
                'updated' => 0,
                'skipped' => [[
                    'section' => 'bakimci_assignment',
                    'reason' => 'Bakimci adi veya telefonu uygun olmadigi icin bakimcilar eslestirilemedi.',
                ]],
            ];
        }

        $caretakerId = $this->findBakimciIdByPhone($pdo, $phone);
        if ($caretakerId > 0) {
            $this->clearOtherHomeCaretakers($pdo, $homeId, $caretakerId);

            $stmt = $pdo->prepare(
                'UPDATE dbo.bakimcilar
                 SET homesId = :homesId,
                     bakimciAdi = :bakimciAdi,
                     bakimcitel = :bakimcitel
                 WHERE id = :id'
            );
            $stmt->execute([
                ':homesId' => $homeId,
                ':bakimciAdi' => $name,
                ':bakimcitel' => $phone,
                ':id' => $caretakerId,
            ]);

            return ['updated' => 1, 'skipped' => []];
        }

        $this->clearOtherHomeCaretakers($pdo, $homeId);

        $stmt = $pdo->prepare(
            'INSERT INTO dbo.bakimcilar (homesId, bakimciAdi, bakimcitel)
             VALUES (:homesId, :bakimciAdi, :bakimcitel)'
        );
        $stmt->execute([
            ':homesId' => $homeId,
            ':bakimciAdi' => $name,
            ':bakimcitel' => $phone,
        ]);

        return ['updated' => 1, 'skipped' => []];
    }

    private function findBakimciIdByPhone(PDO $pdo, string $phone): int
    {
        $stmt = $pdo->prepare(
            "SELECT TOP 1 id
             FROM dbo.bakimcilar
             CROSS APPLY
             (
                SELECT NULLIF(
                    REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(
                        LTRIM(RTRIM(CONVERT(varchar(50), bakimcitel))),
                        '+', ''), ' ', ''), '(', ''), ')', ''), '-', ''), '.', ''), '/', ''), ',', ''), CHAR(9), ''), CHAR(10), ''), CHAR(13), ''),
                    ''
                ) AS cleanTel
             ) p
             CROSS APPLY
             (
                SELECT NULLIF(
                    CASE
                        WHEN LEFT(p.cleanTel, 4) = '0090' AND LEN(p.cleanTel) = 14 THEN '90' + SUBSTRING(p.cleanTel, 5, 10)
                        WHEN LEFT(p.cleanTel, 2) = '90' AND LEN(p.cleanTel) = 12 THEN p.cleanTel
                        WHEN LEFT(p.cleanTel, 1) = '0' AND LEN(p.cleanTel) = 11 THEN '90' + SUBSTRING(p.cleanTel, 2, 10)
                        WHEN LEN(p.cleanTel) = 10 THEN '90' + p.cleanTel
                        ELSE p.cleanTel
                    END,
                    ''
                ) AS normalizedTel
             ) n
             WHERE n.normalizedTel = :phone
             ORDER BY CASE WHEN homesId IS NULL THEN 1 ELSE 0 END ASC, id ASC"
        );
        $stmt->bindValue(':phone', $phone);
        $stmt->execute();

        return (int) $stmt->fetchColumn();
    }

    private function clearOtherHomeCaretakers(PDO $pdo, int $homeId, int $exceptId = 0): void
    {
        if ($homeId <= 0) {
            return;
        }

        $sql = 'UPDATE dbo.bakimcilar SET homesId = NULL WHERE homesId = :homesId';
        $params = [':homesId' => $homeId];

        if ($exceptId > 0) {
            $sql .= ' AND id <> :exceptId';
            $params[':exceptId'] = $exceptId;
        }

        $stmt = $pdo->prepare($sql);
        foreach ($params as $key => $value) {
            $stmt->bindValue($key, $value, PDO::PARAM_INT);
        }
        $stmt->execute();
    }

    private function cleanBakimciName(string $name): string
    {
        $name = str_replace([',', ':', ';', '.'], '', $name);

        return trim($name);
    }

    private function hasLetter(string $value): bool
    {
        return preg_match('/[A-Za-zÇĞİÖŞÜçğıöşü]/u', $value) === 1;
    }

    /**
     * @param array<string,mixed> $payload
     * @return array<int,array<string,mixed>>
     */
    private function mesafelerPayload(array $payload): array
    {
        $value = null;
        if ($this->hasPath($payload, 'mesafeler')) {
            $value = $this->getPath($payload, 'mesafeler');
        }
        if ($this->hasPath($payload, 'konumBilgileri.mesafeler')) {
            $value = $this->getPath($payload, 'konumBilgileri.mesafeler');
        }

        return is_array($value) ? array_values(array_filter($value, 'is_array')) : [];
    }

    /**
     * @param array<int,array<string,mixed>> $rows
     * @return array{updated:int,skipped:array<int,array<string,string>>}
     */
    private function updateMesafeler(PDO $pdo, int $homeId, array $rows): array
    {
        if ($rows === []) {
            return ['updated' => 0, 'skipped' => []];
        }

        $updated = 0;
        $skipped = [];

        foreach ($rows as $index => $row) {
            $id = $this->numericValue($row, ['id']);
            $mesafelerId = $this->numericValue($row, ['mesafelerId', 'mesafeler_id', 'meid']);
            $mesafe = $this->normalizeScalar($this->firstPayloadValue($row, ['mesafe', 'deger', 'value']));
            $birim = $this->normalizeScalar($this->firstPayloadValue($row, ['birim', 'unit']));
            $aciklama = $this->normalizeScalar($this->firstPayloadValue($row, ['aciklama']));

            if ($id <= 0 && $mesafelerId <= 0) {
                $skipped[] = [
                    'section' => 'mesafeler',
                    'index' => (string) $index,
                    'reason' => 'id veya mesafeler_id zorunlu.',
                ];
                continue;
            }

            if ($id > 0) {
                $stmt = $pdo->prepare(
                    'UPDATE mesafelerValues
                     SET mesafe = :mesafe, birim = :birim, aciklama = :aciklama
                     WHERE id = :id AND homesId = :homeId'
                );
                $stmt->execute([
                    ':mesafe' => $mesafe,
                    ':birim' => $birim,
                    ':aciklama' => $aciklama,
                    ':id' => $id,
                    ':homeId' => $homeId,
                ]);

                $updated += $stmt->rowCount();
                continue;
            }

            $stmt = $pdo->prepare(
                'UPDATE mesafelerValues
                 SET mesafe = :mesafe, birim = :birim, aciklama = :aciklama
                 WHERE homesId = :homeId AND mesafelerId = :mesafelerId'
            );
            $stmt->execute([
                ':mesafe' => $mesafe,
                ':birim' => $birim,
                ':aciklama' => $aciklama,
                ':homeId' => $homeId,
                ':mesafelerId' => $mesafelerId,
            ]);

            if ($stmt->rowCount() > 0) {
                $updated += $stmt->rowCount();
                continue;
            }

            $stmt = $pdo->prepare(
                'INSERT INTO mesafelerValues (homesId, mesafelerId, mesafe, birim, aciklama)
                 VALUES (:homeId, :mesafelerId, :mesafe, :birim, :aciklama)'
            );
            $stmt->execute([
                ':homeId' => $homeId,
                ':mesafelerId' => $mesafelerId,
                ':mesafe' => $mesafe,
                ':birim' => $birim,
                ':aciklama' => $aciklama,
            ]);
            $updated++;
        }

        return ['updated' => $updated, 'skipped' => $skipped];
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
     * @param array<string,mixed> $updates
     * @param array<string,mixed> $payload
     * @return array{id:int,inserted_columns:array<int,string>,skipped_columns:array<int,array<string,string>>}
     */
    private function insertHome(PDO $pdo, array $updates, array $payload): array
    {
        $existingColumns = $this->homesColumnsForCreate($pdo);
        $insertValues = $updates;
        $skippedColumns = [];

        if (isset($existingColumns['site']) && !array_key_exists('site', $insertValues)) {
            $insertValues['site'] = $this->siteId($payload);
        }
        if (isset($existingColumns['aktif']) && !array_key_exists('aktif', $insertValues)) {
            $insertValues['aktif'] = 0;
        }
        // Kur gonderilmediyse (orn. TL villada alan gizli) NULL kalmasin, 0 yazilsin.
        if (isset($existingColumns['kur']) && !array_key_exists('kur', $insertValues)) {
            $insertValues['kur'] = 0;
        }
        if (isset($existingColumns['template'], $existingColumns['aktif'])
            && !empty($insertValues['template'])
            && (int) $insertValues['template'] === 1
        ) {
            $insertValues['aktif'] = 0;
            if (isset($existingColumns['siralama']) && !array_key_exists('siralama', $insertValues)) {
                $insertValues['siralama'] = 9999;
            }
        }
        if (isset($existingColumns['url']) && !array_key_exists('url', $insertValues) && array_key_exists('baslik', $insertValues)) {
            $insertValues['url'] = $this->slugValue((string) $insertValues['baslik']);
        }
        // Eski panelin bos birakmadigi kolonlar NULL kalmasin: klasik ASP siteleri (orn. vilbox) NULL'da villa sayfasinda
        // 500 veriyordu. Eski panel gibi bos metin yazilir; oda_sayisi gelmediyse yatak odasi sayisi.
        // evkodu bos metin: homes_code otomatik modu bos kodu yine doldurur.
        foreach (['ust_url', 'harita', 'evkodu', 'fiyat_notu', 'canonical'] as $textColumn) {
            if (isset($existingColumns[$textColumn]) && ($insertValues[$textColumn] ?? null) === null) {
                $insertValues[$textColumn] = '';
            }
        }
        if (isset($existingColumns['oda_sayisi']) && ($insertValues['oda_sayisi'] ?? null) === null) {
            $insertValues['oda_sayisi'] = (int) ($insertValues['yatak_odasi'] ?? 0);
        }
        if (isset($existingColumns['n_emlak_bolgesi']) && !array_key_exists('n_emlak_bolgesi', $insertValues) && array_key_exists('emlak_bolgesi', $insertValues)) {
            $insertValues['n_emlak_bolgesi'] = $insertValues['emlak_bolgesi'];
        }
        if (isset($existingColumns['id']) && empty($existingColumns['id']['is_identity']) && !array_key_exists('id', $insertValues)) {
            $insertValues['id'] = $this->nextHomeId($pdo);
        }

        $columns = [];
        $placeholders = [];
        $params = [];
        $insertedColumns = [];
        $index = 0;

        foreach ($insertValues as $column => $value) {
            if ($this->safeColumn($column) === false || !isset($existingColumns[strtolower($column)])) {
                continue;
            }

            $columnInfo = $existingColumns[strtolower($column)];
            if (!empty($columnInfo['is_identity'])) {
                continue;
            }

            $normalized = $this->normalizeForColumn($column, $value, $columnInfo);
            if (!$normalized['ok']) {
                $skippedColumns[] = [
                    'column' => $column,
                    'reason' => $normalized['reason'],
                ];
                continue;
            }

            $param = ':p' . $index++;
            $columns[] = '[' . $column . ']';
            $placeholders[] = $param;
            $params[$param] = $normalized['value'];
            $insertedColumns[] = $column;
        }

        if ($columns === []) {
            throw new HttpException('Gecerli homes alani bulunamadi.', 'VALIDATION', 422);
        }

        $hasIdentityId = isset($existingColumns['id']) && !empty($existingColumns['id']['is_identity']);
        $insertSql = 'INSERT INTO homes (' . implode(', ', $columns) . ')
             VALUES (' . implode(', ', $placeholders) . ')';
        if ($hasIdentityId) {
            $insertSql .= '; SELECT CAST(SCOPE_IDENTITY() AS int) AS id';
        }

        $stmt = $pdo->prepare($insertSql);
        foreach ($params as $key => $value) {
            $stmt->bindValue($key, $value, is_int($value) ? PDO::PARAM_INT : PDO::PARAM_STR);
        }
        $stmt->execute();

        $id = 0;
        if (isset($insertValues['id']) && is_numeric($insertValues['id'])) {
            $id = (int) $insertValues['id'];
        } elseif ($hasIdentityId) {
            $id = $this->insertedIdentityId($stmt);
        }

        if ($id <= 0) {
            throw new HttpException('Olusturulan emlak ID degeri alinamadi.', 'DB_CREATE_FAILED', 500);
        }

        return [
            'id' => $id,
            'inserted_columns' => $insertedColumns,
            'skipped_columns' => $skippedColumns,
        ];
    }

    private function insertedIdentityId(PDOStatement $stmt): int
    {
        do {
            if ($stmt->columnCount() > 0) {
                $value = $stmt->fetchColumn();
                if (is_numeric($value)) {
                    return (int) $value;
                }
            }
        } while ($stmt->nextRowset());

        return 0;
    }

    /**
     * @return array<string,array{data_type:string,is_identity:bool}>
     */
    private function homesColumnsForCreate(PDO $pdo): array
    {
        $stmt = $pdo->query(
            "SELECT COLUMN_NAME,
                    DATA_TYPE,
                    COLUMNPROPERTY(OBJECT_ID(TABLE_SCHEMA + '.' + TABLE_NAME), COLUMN_NAME, 'IsIdentity') AS IsIdentity
             FROM INFORMATION_SCHEMA.COLUMNS
             WHERE TABLE_NAME = 'homes'"
        );
        $columns = [];

        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $name = strtolower((string) ($row['COLUMN_NAME'] ?? ''));
            if ($name !== '') {
                $columns[$name] = [
                    'data_type' => strtolower((string) ($row['DATA_TYPE'] ?? '')),
                    'is_identity' => (int) ($row['IsIdentity'] ?? 0) === 1,
                ];
            }
        }

        return $columns;
    }

    private function nextHomeId(PDO $pdo): int
    {
        $row = $pdo->query('SELECT ISNULL(MAX(id), 0) + 1 AS nextId FROM homes')->fetch(PDO::FETCH_ASSOC);

        return (int) ($row['nextId'] ?? 1);
    }

    private function slugValue(string $value): string
    {
        $value = trim($value);
        if ($value === '') {
            return '';
        }

        $value = strtr($value, [
            'Ç' => 'C', 'Ğ' => 'G', 'İ' => 'I', 'Ö' => 'O', 'Ş' => 'S', 'Ü' => 'U',
            'ç' => 'c', 'ğ' => 'g', 'ı' => 'i', 'ö' => 'o', 'ş' => 's', 'ü' => 'u',
        ]);
        $value = strtolower($value);
        $value = preg_replace('/[^a-z0-9]+/', '-', $value);
        $value = trim((string) $value, '-');

        return $value !== '' ? $value : 'villa';
    }
    /**
     * @return array<string,array{data_type:string}>
     */
    private function homesColumns(PDO $pdo): array
    {
        $stmt = $pdo->query("SELECT COLUMN_NAME, DATA_TYPE FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_NAME = 'homes'");
        $columns = [];

        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $name = strtolower((string) ($row['COLUMN_NAME'] ?? ''));
            if ($name !== '') {
                $columns[$name] = [
                    'data_type' => strtolower((string) ($row['DATA_TYPE'] ?? '')),
                ];
            }
        }

        return $columns;
    }

    /**
     * @param mixed $value
     * @param array{data_type:string} $columnInfo
     * @return array{ok:bool,value:mixed,reason:string}
     */
    private function normalizeForColumn(string $column, $value, array $columnInfo): array
    {
        $type = $columnInfo['data_type'];
        $intTypes = ['bigint', 'int', 'smallint', 'tinyint', 'bit'];

        if (in_array($type, $intTypes, true)) {
            $value = trim((string) $value);
            if ($value === '') {
                return ['ok' => true, 'value' => 0, 'reason' => ''];
            }
            if (strpos($value, ',') !== false || strpos($value, '#') !== false) {
                return [
                    'ok' => false,
                    'value' => null,
                    'reason' => 'Virgullu/coklu deger int kolona yazilamaz.',
                ];
            }
            if (!is_numeric($value)) {
                return [
                    'ok' => false,
                    'value' => null,
                    'reason' => 'Sayisal olmayan deger int kolona yazilamaz.',
                ];
            }

            return ['ok' => true, 'value' => (int) $value, 'reason' => ''];
        }

        return ['ok' => true, 'value' => $value, 'reason' => ''];
    }

    private function safeColumn(string $column): bool
    {
        return preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $column) === 1;
    }

    /**
     * @param array<string,mixed> $payload
     */
    private function hasBakimciContactPayload(array $payload): bool
    {
        foreach ([
                     'bakimciAdres',
                     'bakimciadres',
                     'address',
                     'adres',
                     'bakimciEmail',
                     'bakimciemail',
                     'email',
                     'eposta',
                     'genelBilgiler.iletisimBilgileri.bakimciBilgisi.adres',
                     'genelBilgiler.iletisimBilgileri.bakimciBilgisi.address',
                     'genelBilgiler.iletisimBilgileri.bakimciBilgisi.eposta',
                     'genelBilgiler.iletisimBilgileri.bakimciBilgisi.email',
                 ] as $path) {
            if ($this->hasPath($payload, $path)) {
                return true;
            }
        }

        return false;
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
     * @param array<string,mixed> $payload
     * @param array<int,string> $paths
     * @return array{exists:bool,value:mixed}
     */
    private function firstExistingPath(array $payload, array $paths): array
    {
        foreach ($paths as $path) {
            if ($this->hasPath($payload, $path)) {
                return [
                    'exists' => true,
                    'value' => $this->getPath($payload, $path),
                ];
            }
        }

        return [
            'exists' => false,
            'value' => '',
        ];
    }

    /**
     * @param array<string,mixed> $payload
     * @param array<int,string> $paths
     * @param mixed $fallback
     */
    private function firstNonEmptyPayloadValue(array $payload, array $paths, $fallback): string
    {
        foreach ($paths as $path) {
            if (!$this->hasPath($payload, $path)) {
                continue;
            }

            $value = $this->normalizeScalar($this->getPath($payload, $path));
            if ($value !== '') {
                return (string) $value;
            }
        }

        return (string) $fallback;
    }

    private function normalizePhone(string $phone): string
    {
        $phone = str_replace(['+', ' ', '(', ')', '-', '.', '/', ',', "\t", "\n", "\r"], '', trim($phone));
        if ($phone === '') {
            return '';
        }

        if (strpos($phone, '0090') === 0 && strlen($phone) === 14) {
            return '90' . substr($phone, 4, 10);
        }

        if (strpos($phone, '90') === 0 && strlen($phone) === 12) {
            return substr($phone, 0, 20);
        }

        if (strpos($phone, '0') === 0 && strlen($phone) === 11) {
            return '90' . substr($phone, 1, 10);
        }

        if (strlen($phone) === 10) {
            return '90' . $phone;
        }

        return substr($phone, 0, 20);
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
     * homes.doviz degeri. Panel ve site (Finance.Currency.CurrencyName ile join) 'tl' / 'dolar' / 'euro' / 'pound' bekler.
     * Frontend para birimini Finance.Currency.CurrencyId olarak gonderir: sayi gelirse CurrencyName'e cevrilir
     * (eskiden '1' yaziliyordu, sitenin detay sorgusu villayi bulamiyordu).
     */
    private function currencyDbValue(string $value): string
    {
        $currency = strtolower(trim($value));

        if ($currency !== '' && ctype_digit($currency)) {
            try {
                $stmt = $this->db->pdo()->prepare(
                    "IF OBJECT_ID(N'Finance.Currency', N'U') IS NOT NULL
                        SELECT TOP 1 CurrencyName FROM Finance.Currency WHERE CurrencyId = :id
                     ELSE SELECT CAST(NULL AS nvarchar(50))"
                );
                $stmt->execute([':id' => (int) $currency]);
                $name = strtolower(trim((string) $stmt->fetchColumn()));
                if ($name !== '') {
                    return $name;
                }
            } catch (\Throwable $e) {
                // tablo/sorgu yoksa asagidaki sabit eslemeye dus
            }
            $byId = ['1' => 'tl', '2' => 'dolar', '3' => 'euro', '4' => 'pound'];
            if (isset($byId[$currency])) {
                return $byId[$currency];
            }
        }

        switch ($currency) {
            case 'try':
            case 'tl':
                return 'tl';
            case 'usd':
            case 'dolar':
                return 'dolar';
            case 'eur':
            case 'euro':
                return 'euro';
            case 'gbp':
            case 'pound':
                return 'pound';
            default:
                return $currency;
        }
    }

    /**
     * @param array<string,mixed> $payload
     */
    private function siteId(array $payload): int
    {
        $site = $payload['site'] ?? $this->request->query('site', 1);

        return is_numeric($site) && (int) $site > 0 ? (int) $site : 1;
    }

    private function configuredSiteSuffix(int $siteId): string
    {
        $suffixes = $this->app['site_column_suffixes'] ?? [];
        $suffix = is_array($suffixes) && array_key_exists($siteId, $suffixes)
            ? (string) $suffixes[$siteId]
            : '';

        return $this->safeDbTableSuffix($suffix);
    }

    private function safeDbTableSuffix(string $suffix): string
    {
        if ($suffix === '' || preg_match('/^_[A-Za-z0-9]+$/', $suffix) === 1) {
            return $suffix;
        }

        return '';
    }

    /**
     * @param array<string,mixed> $payload
     * @return array<int,string>
     */
    private function skippedRelatedSections(array $payload): array
    {
        $sections = [];
        foreach ([
                     'havuzlar',
                     'odalar',
                     'sezonlar',
                     'ekstraucretler',
                     'ekstraUcretler',
                     'indirimler',
                     'konumnotlari',
                     'ozelliklerVeOlanaklar.havuzlar',
                     'ozelliklerVeOlanaklar.odalar',
                     'fiyatlandirmaVeKurallar.donemselFiyatlandirma.sezonlar',
                     'fiyatlandirmaVeKurallar.ekstraUcretler',
                     'fiyatlandirmaVeKurallar.indirimler',
                     'konumBilgileri.konumNotlari',
                 ] as $path) {
            if ($this->hasPath($payload, $path)) {
                $sections[] = $path;
            }
        }

        return $sections;
    }
}
