<?php

declare(strict_types=1);

namespace App\Controller;

use App\Core\HttpException;
use App\Support\LegacySql;
use App\Support\Uploads;
use PDO;

/*
 * Ev sahibi kaynagi (dbo.kullanici, yetki = 2).
 *   POST /backend-api/homeowner -> yeni ev sahibi ekler (ilan duzenleme > Ev Sahibi Ekle)
 *   GET  /backend-api/homeowner/list -> tum ev sahipleri (arama + sayfalama)
 *   GET  /backend-api/homeowner/detail -> tek ev sahibi (id ile)
 *   POST /backend-api/homeowner/update -> ad / soyad / tel / email / adres gunceller
 *   POST /backend-api/homeowner/delete -> ev sahibini pasife alir (aktif = 0; kayit silinmez)
 *   POST /backend-api/homeowner/merge -> iki ev sahibini birlestirir (villalar ve hesaplar hedefe gecer, kaynak pasif)
 *   POST /backend-api/homeowner/match -> Natsisa kisisine en cok benzeyen ev sahipleri (puanli)
 *   GET  /backend-api/homeowner/villas -> ev sahibine bagli villalar (homes.evsahibi)
 *   GET  /backend-api/homeowner/villa-options -> baglanabilecek villalar (arama)
 *   POST /backend-api/homeowner/assign -> villayi ev sahibine baglar
 *   POST /backend-api/homeowner/unassign -> villayi ev sahibinden ayirir (homes.evsahibi = 0, panel ev_kaldir gibi)
 *   GET  /backend-api/homeowner/bank-accounts -> ev sahibinin banka hesaplari (hesaplar.kullanici = ownerId)
 *   POST /backend-api/homeowner/bank-accounts/save -> hesap ekler / gunceller (silme yok: BTrans kayitlar.btrans_iban = hesaplar.id)
 *
 * Villalar kismi panel profil.asp (ev sahibi > Villalar sekmesi) karsiligi. Natsisa'daki ev sahipleri panelden
 * kopyalanmis kisilerdir ve panel id'si tutulmaz; bu yuzden once match ile paneldeki ev sahibi bulunur
 * (her seferinde yeniden puanlanir, secim saklanmaz).
 *
 * Panel yeni_kullanici_ekle.asp (yetki=2) karsiligi; farklar:
 * - aktif = 1 eklenir (ilan formundaki ev sahibi listesi sadece aktif=1 olanlari gosterir).
 * - Panel girisi verilmez: kullanici_adi bos/NULL, sifre rastgele (bilinmeyen) bir degerdir.
 * - Ayni telefonla kayitli ev sahibi varsa yeni kayit acilmaz, mevcut kayit doner (existing = true).
 */
final class HomeownerController extends Controller
{
    use LegacySql;

    /**
     * Ev sahibi ekler.
     *
     * @Post
     * @body name string Ad soyad (ad/soyad verilmezse buradan bolunur: son kelime soyad)
     * @body ad string Opsiyonel ad
     * @body soyad string Opsiyonel soyad
     * @body tel string Telefon
     * @body email string Opsiyonel e-posta
     * @body adres string Opsiyonel adres
     * @body tur int Opsiyonel tur: 1 bireysel, 2 tuzel kisi (kullanici.vkTuru)
     * @body tc string Opsiyonel TC kimlik no (11 hane)
     * @body unvan string Opsiyonel firma unvani (kullanici.vkUnvan)
     * @body vkn string Opsiyonel vergi kimlik no (10 hane; kullanici.vkN)
     * @body iban string Opsiyonel IBAN (hesaplar tablosuna ilk hesap olarak yazilir)
     * @body hesapAdi string Opsiyonel banka hesap sahibi
     * @body onExisting string Ayni telefon kayitliysa: use (varsayilan, mevcut kayit doner) | ask (hicbir sey yazilmaz, conflict + matches doner) | new (yine de yeni kayit)
     */
    public function create(): void
    {
        $ad = $this->cleanName((string) $this->inputAny(['ad', 'isim'], ''));
        $soyad = $this->cleanName((string) $this->inputAny(['soyad', 'soyisim'], ''));
        if ($ad === '' && $soyad === '') {
            $split = $this->splitName((string) $this->inputAny(['name', 'ad_soyad', 'adSoyad'], ''));
            $ad = $split['ad'];
            $soyad = $split['soyad'];
        }
        if (!$this->hasLetter($ad . $soyad)) {
            throw new HttpException('Ev sahibi adı harf içermeli.', 'VALIDATION', 422);
        }

        $tel = trim((string) $this->inputAny(['tel', 'phone', 'telefon'], ''));
        $email = trim((string) $this->inputAny(['email', 'eposta'], ''));
        $adres = trim((string) $this->inputAny(['adres', 'address'], ''));

        if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new HttpException('E-posta adresi geçersiz.', 'VALIDATION', 422);
        }

        $onExisting = trim((string) $this->inputAny(['onExisting'], 'use'));
        if (!in_array($onExisting, ['use', 'ask', 'new'], true)) {
            throw new HttpException('onExisting use, ask veya new olmalı.', 'VALIDATION', 422);
        }
        $tur = trim((string) $this->inputAny(['tur'], ''));
        if ($tur !== '' && $tur !== '1' && $tur !== '2') {
            throw new HttpException('Ev sahibi türü geçersiz.', 'VALIDATION', 422);
        }
        $tc = (string) preg_replace('/\s+/', '', (string) $this->inputAny(['tc'], ''));
        if ($tc !== '' && !preg_match('/^[0-9]{11}$/', $tc)) {
            throw new HttpException('TC kimlik no 11 haneli olmalı.', 'VALIDATION', 422);
        }
        $vkn = (string) preg_replace('/\s+/', '', (string) $this->inputAny(['vkn'], ''));
        if ($vkn !== '' && !preg_match('/^[0-9]{10}$/', $vkn)) {
            throw new HttpException('Vergi kimlik no 10 haneli olmalı.', 'VALIDATION', 422);
        }
        $unvan = $this->cleanName((string) $this->inputAny(['unvan'], ''));
        $iban = $this->cleanIban((string) $this->inputAny(['iban'], ''));
        $hesapAdi = $this->cleanName((string) $this->inputAny(['hesapAdi'], ''));

        $pdo = $this->db->pdo();

        // Ayni telefonla kayitli ev sahibi varsa onu don (cift kayit acilmasin); ask / new icin yukaridaki aciklamaya bakin.
        $phoneKey = $this->phoneKey($tel);
        if ($phoneKey !== '' && $onExisting === 'ask') {
            $matches = $this->findOwnersByPhone($pdo, $phoneKey);
            if ($matches !== []) {
                $this->response->success(['conflict' => true, 'matches' => $matches]);
                return;
            }
        }
        if ($phoneKey !== '' && $onExisting === 'use') {
            $existingId = $this->findOwnerByPhone($pdo, $phoneKey);
            if ($existingId > 0) {
                // Pasife alinmis ev sahibi yeniden eklenmek isteniyorsa yeni kayit acilmaz, tekrar aktif edilir.
                $existing = $this->fetchOwner($pdo, $existingId);
                $reactivated = false;
                if ((int) ($existing['aktif'] ?? 1) === 0 && isset($this->kullaniciColumns($pdo)['aktif'])) {
                    $pdo->prepare('UPDATE dbo.kullanici SET aktif = 1 WHERE id = :id AND yetki = 2')->execute([':id' => $existingId]);
                    $this->writeLog($pdo, 'ev_sahibi_aktif', $existingId, sprintf(
                        'Pasif ev sahibi yeniden aktif edildi: %s #%d',
                        (string) $existing['name'],
                        $existingId
                    ));
                    $existing = $this->fetchOwner($pdo, $existingId);
                    $reactivated = true;
                }
                $this->response->success([
                    'homeowner' => $existing,
                    'existing' => true,
                    'reactivated' => $reactivated,
                ]);
                return;
            }
        }

        $columns = $this->kullaniciColumns($pdo);
        $values = [
            'ad' => $ad,
            'soyad' => $soyad,
            'tel' => $tel !== '' ? $tel : null,
            'yetki' => 2,
            'aktif' => 1,
        ];
        if (isset($columns['email'])) {
            $values['email'] = $email !== '' ? $email : null;
        }
        if (isset($columns['adres'])) {
            $values['adres'] = $adres !== '' ? $adres : null;
        }
        // Fatura / BTrans alanlari her sitenin tablosunda yok.
        foreach (['vkTuru' => $tur !== '' ? (int) $tur : '', 'tc' => $tc, 'vkUnvan' => $unvan, 'vkN' => $vkn] as $column => $value) {
            if ($value !== '' && isset($columns[strtolower($column)])) {
                $values[$column] = $value;
            }
        }
        if (isset($columns['resim'])) {
            $values['resim'] = 'profile.jpg';
        }
        // Panel girisi yok: kullanici adi NULL (zorunluysa tahmin edilemez bir deger), sifre rastgele.
        if (isset($columns['kullanici_adi']) && !$columns['kullanici_adi']) {
            $values['kullanici_adi'] = 'evsahibi_' . bin2hex(random_bytes(6));
        }
        if (isset($columns['sifre'])) {
            $values['sifre'] = bin2hex(random_bytes(16));
        }

        // NOT NULL kolona NULL yazilmasin: zorunlu metin kolonlarinda bos metin kullanilir.
        foreach ($values as $column => $value) {
            if ($value === null && isset($columns[$column]) && !$columns[$column]) {
                $values[$column] = '';
            }
        }

        // SET NOCOUNT + SCOPE_IDENTITY ile eklenir (OUTPUT INSERTED trigger'li tabloda hata, sqlsrv'de id 0 donebiliyor).
        // Gonderilmeyen NOT NULL + varsayilansiz kolonlar eski panel kayitlari gibi bos deger alir.
        // Ev sahibi ve ilk banka hesabi birlikte yazilir; biri yazilamazsa ikisi de geri alinir.
        $pdo->beginTransaction();
        try {
            $id = $this->insertRow($pdo, 'kullanici', $values);
            $bankColumns = $iban !== '' ? $this->ownerAccountColumns($pdo) : [];
            if (isset($bankColumns['iban'])) {
                $account = [$bankColumns['iban'] => $iban];
                if (isset($bankColumns['hesapAdi'])) {
                    $account[$bankColumns['hesapAdi']] = $hesapAdi !== '' ? $hesapAdi : $this->cleanName($ad . ' ' . $soyad);
                }
                $this->insertOwnerAccount($pdo, $id, $account);
            }
            $pdo->commit();
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }

        $this->writeLog($pdo, 'ev_sahibi_ekle', $id, sprintf('Ev sahibi eklendi: %s #%d', $this->cleanName($ad . ' ' . $soyad), $id));

        $this->response->success([
            'homeowner' => $this->fetchOwner($pdo, $id),
            'existing' => false,
            'reactivated' => false,
        ], 201);
    }

    /**
     * Tum ev sahipleri. Arama PHP'de yapilir (Turkce harf farki yok sayilsin diye): q'daki her kelime ad soyad, unvan, e-posta,
     * villa adi veya villa kodunda gecmeli; rakam aramasi telefon / TC / VKN / IBAN icinde ve id'de de aranir. q bossa hepsi doner.
     *
     * @Get("list")
     * @query q string Arama metni
     * @query page int Sayfa (varsayilan 1)
     * @query perPage int Sayfa boyutu (varsayilan 20, en fazla 100)
     * @query status string all (varsayilan) | active | passive
     */
    public function listOwners(): void
    {
        $q = mb_substr(trim((string) $this->request->query('q', '')), 0, 100, 'UTF-8');
        $page = max(1, (int) $this->request->query('page', 1));
        $perPage = min(100, max(1, (int) $this->request->query('perPage', 20)));
        $status = trim((string) $this->request->query('status', 'all'));
        if (!in_array($status, ['all', 'active', 'passive'], true)) {
            throw new HttpException('status all, active veya passive olmalı.', 'VALIDATION', 422);
        }

        $pdo = $this->db->pdo();
        $columns = $this->kullaniciColumns($pdo);
        $select = ['k.id', 'k.ad', 'k.soyad', 'k.tel'];
        foreach (['email' => 'email', 'tc' => 'tc', 'vkunvan' => 'vkUnvan', 'vkn' => 'vkN', 'aktif' => 'aktif'] as $lower => $column) {
            $select[] = isset($columns[$lower]) ? "k.{$column}" : "NULL AS {$column}";
        }
        $rows = $pdo->query('SELECT ' . implode(', ', $select) . ' FROM dbo.kullanici k WHERE k.yetki = 2')->fetchAll(PDO::FETCH_ASSOC);
        $villasByOwner = $this->villasByOwner($pdo);
        $ibansByOwner = $q !== '' ? $this->ibansByOwner($pdo) : [];

        $items = [];
        foreach ($rows as $row) {
            $id = (int) $row['id'];
            // aktif kolonu olmayan sitede herkes aktif sayilir.
            $active = isset($columns['aktif']) ? (int) ($row['aktif'] ?? 0) : 1;
            if (($status === 'active' && $active !== 1) || ($status === 'passive' && $active === 1)) {
                continue;
            }
            $villas = $villasByOwner[$id] ?? [];
            $matched = $q !== '' ? $this->searchOwnerRow($q, $row, $villas, $ibansByOwner[$id] ?? []) : [];
            if ($q !== '' && $matched === []) {
                continue;
            }
            $name = $this->cleanName(trim((string) ($row['ad'] ?? '')) . ' ' . trim((string) ($row['soyad'] ?? '')));
            $items[] = [
                'id' => $id,
                'name' => $name,
                'phone' => trim((string) ($row['tel'] ?? '')),
                'email' => trim((string) ($row['email'] ?? '')),
                'companyTitle' => trim((string) ($row['vkUnvan'] ?? '')),
                'aktif' => $active,
                'villaCount' => count($villas),
                'villas' => array_column(array_slice($villas, 0, 3), 'title'),
                'matched' => $matched,
                '_sort' => [$active === 1 ? 0 : 1, $matched === [] || in_array('Ad soyad', $matched, true) ? 0 : 1, $this->textKey($name), $id],
            ];
        }

        usort($items, static function (array $a, array $b): int {
            return $a['_sort'] <=> $b['_sort'];
        });
        $total = count($items);
        $items = array_map(static function (array $item): array {
            unset($item['_sort']);

            return $item;
        }, array_slice($items, ($page - 1) * $perPage, $perPage));

        $this->response->success(['homeowners' => $items, 'total' => $total, 'page' => $page, 'perPage' => $perPage]);
    }

    /**
     * Ev sahibi aramaya uyuyorsa eslesen alanlarin adlari, uymuyorsa bos dizi.
     *
     * @param array<string,mixed> $row
     * @param array<int,array{title:string,code:string}> $villas
     * @param string[] $ibans
     * @return string[]
     */
    private function searchOwnerRow(string $q, array $row, array $villas, array $ibans): array
    {
        $matched = [];

        // Rakam aramasi (bosluk, +, -, parantez yok sayilir).
        if (preg_match('/^[0-9\s()+.\-]+$/', $q) === 1) {
            $digits = (string) preg_replace('/\D+/', '', $q);
            if ($digits !== '' && $digits === (string) (int) $row['id']) {
                $matched[] = 'Panel ID';
            }
            if (strlen($digits) >= 3) {
                $phoneDigits = (string) preg_replace('/\D+/', '', (string) ($row['tel'] ?? ''));
                // 0 / 90 / 0090 on ekleri aramada fark yaratmasin.
                $needle = strlen($digits) >= 10 ? substr($digits, -10) : ltrim($digits, '0');
                if ($needle !== '' && strpos($phoneDigits, $needle) !== false) {
                    $matched[] = 'Telefon';
                }
                if (strpos((string) preg_replace('/\D+/', '', (string) ($row['tc'] ?? '')), $digits) !== false) {
                    $matched[] = 'TC kimlik no';
                }
                if (strpos((string) preg_replace('/\D+/', '', (string) ($row['vkN'] ?? '')), $digits) !== false) {
                    $matched[] = 'VKN';
                }
            }
        }

        $ibanNeedle = strtoupper((string) preg_replace('/[^A-Za-z0-9]+/', '', $q));
        if (strlen($ibanNeedle) >= 4 && preg_match('/[0-9]/', $ibanNeedle) === 1) {
            foreach ($ibans as $iban) {
                if (strpos($iban, $ibanNeedle) !== false) {
                    $matched[] = 'IBAN';
                    break;
                }
            }
        }

        $words = array_values(array_filter(array_map([$this, 'textKey'], preg_split('/\s+/u', $q) ?: []), static function (string $word): bool {
            return $word !== '';
        }));
        if ($words === []) {
            return $matched;
        }

        $fields = [
            'Ad soyad' => $this->textKey((string) ($row['ad'] ?? '') . (string) ($row['soyad'] ?? '')),
            'Unvan' => $this->textKey((string) ($row['vkUnvan'] ?? '')),
            'E-posta' => $this->textKey((string) ($row['email'] ?? '')),
        ];
        $villaText = [];
        foreach ($villas as $villa) {
            $villaText[] = $this->textKey($villa['title']) . ' ' . $this->textKey($villa['code']);
        }
        $fields['Villa'] = implode(' ', $villaText);

        $textMatched = [];
        foreach ($words as $word) {
            $found = false;
            foreach ($fields as $label => $text) {
                if ($text !== '' && strpos($text, $word) !== false) {
                    $textMatched[$label] = true;
                    $found = true;
                }
            }
            if (!$found) {
                return $matched;
            }
        }

        return array_values(array_unique(array_merge($matched, array_keys($textMatched))));
    }

    /**
     * Silinmemis villalar, ev sahibi id'sine gore.
     *
     * @return array<int,array<int,array{title:string,code:string}>>
     */
    private function villasByOwner(PDO $pdo): array
    {
        $code = $this->hasHomesColumn($pdo, 'evkodu') ? 'homes.evkodu' : "N''";
        $deleted = $this->hasHomesColumn($pdo, 'isdeleted') ? ' AND ISNULL(homes.isDeleted, 0) = 0' : '';
        $stmt = $pdo->query(
            "SELECT TRY_CONVERT(int, homes.evsahibi) AS owner_id, homes.baslik, {$code} AS evkodu
             FROM homes
             WHERE TRY_CONVERT(int, homes.evsahibi) > 0{$deleted}
             ORDER BY homes.baslik, homes.id"
        );
        $result = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $result[(int) $row['owner_id']][] = [
                'title' => trim((string) ($row['baslik'] ?? '')),
                'code' => trim((string) ($row['evkodu'] ?? '')),
            ];
        }

        return $result;
    }

    /**
     * @return array<int,string[]>
     */
    private function ibansByOwner(PDO $pdo): array
    {
        if (!isset($this->ownerAccountColumns($pdo)['iban'])) {
            return [];
        }
        $stmt = $pdo->query('SELECT TRY_CONVERT(int, h.kullanici) AS owner_id, h.iban FROM hesaplar h WHERE TRY_CONVERT(int, h.kullanici) > 0');
        $result = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $key = $this->ibanKey((string) ($row['iban'] ?? ''));
            if ($key !== '') {
                $result[(int) $row['owner_id']][] = $key;
            }
        }

        return $result;
    }

    /**
     * Tek ev sahibi (pasif olanlar da doner; aktif alanina bakin).
     *
     * @Get("detail")
     * @query ownerId int required Paneldeki ev sahibi id'si (kullanici.id)
     */
    public function detail(): void
    {
        $ownerId = $this->queryId('ownerId');
        $pdo = $this->db->pdo();

        $this->response->success(['homeowner' => $this->requireOwner($pdo, $ownerId)]);
    }

    /**
     * Ev sahibini gunceller. Sadece body'de gonderilen alanlar degisir (ad/soyad ya da name, tel, email, adres).
     * Telefon baska bir ev sahibinde kayitliysa guncellenmez (cift kayit olmasin).
     *
     * @Post("update")
     * @body ownerId int required Paneldeki ev sahibi id'si
     * @body name string Ad soyad (ad/soyad verilmezse buradan bolunur: son kelime soyad)
     * @body ad string Ad
     * @body soyad string Soyad
     * @body tel string Telefon
     * @body email string E-posta
     * @body adres string Adres
     * @body aktif int Sadece 1: pasif ev sahibini tekrar aktif eder (pasife almak icin homeowner/delete)
     */
    public function update(): void
    {
        $ownerId = $this->bodyId('ownerId');
        $pdo = $this->db->pdo();
        $before = $this->requireOwner($pdo, $ownerId);
        $columns = $this->kullaniciColumns($pdo);
        $body = $this->request->json();
        $has = function (array $keys) use ($body): bool {
            foreach ($keys as $key) {
                if (array_key_exists($key, $body)) {
                    return true;
                }
            }

            return false;
        };

        $values = [];
        if ($has(['ad', 'soyad'])) {
            $ad = $has(['ad']) ? $this->cleanName((string) $this->inputAny(['ad'], '')) : (string) $before['ad'];
            $soyad = $has(['soyad']) ? $this->cleanName((string) $this->inputAny(['soyad'], '')) : (string) $before['soyad'];
            $values['ad'] = $ad;
            $values['soyad'] = $soyad;
        } elseif ($has(['name'])) {
            $split = $this->splitName((string) $this->inputAny(['name'], ''));
            $values['ad'] = $split['ad'];
            $values['soyad'] = $split['soyad'];
        }
        if (isset($values['ad']) && !$this->hasLetter($values['ad'] . $values['soyad'])) {
            throw new HttpException('Ev sahibi adı harf içermeli.', 'VALIDATION', 422);
        }

        if ($has(['tel'])) {
            $tel = trim((string) $this->inputAny(['tel'], ''));
            $phoneKey = $this->phoneKey($tel);
            if ($phoneKey !== '') {
                $otherId = $this->findOwnerByPhone($pdo, $phoneKey, $ownerId);
                if ($otherId > 0) {
                    throw new HttpException(sprintf('Bu telefon başka bir ev sahibinde kayıtlı (#%d).', $otherId), 'VALIDATION', 422);
                }
            }
            $values['tel'] = $tel !== '' ? $tel : null;
        }
        if ($has(['email']) && isset($columns['email'])) {
            $email = trim((string) $this->inputAny(['email'], ''));
            if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
                throw new HttpException('E-posta adresi geçersiz.', 'VALIDATION', 422);
            }
            $values['email'] = $email !== '' ? $email : null;
        }
        if ($has(['adres']) && isset($columns['adres'])) {
            $adres = trim((string) $this->inputAny(['adres'], ''));
            $values['adres'] = $adres !== '' ? $adres : null;
        }

        if ($has(['aktif']) && isset($columns['aktif'])) {
            if ((int) $this->inputAny(['aktif'], 0) !== 1) {
                throw new HttpException('Ev sahibi pasife alınırken silme ucu kullanılmalı.', 'VALIDATION', 422);
            }
            $values['aktif'] = 1;
        }

        if ($values === []) {
            throw new HttpException('Güncellenecek alan gönderilmedi.', 'VALIDATION', 422);
        }

        $sets = [];
        $params = [':id' => $ownerId];
        foreach ($values as $column => $value) {
            // NOT NULL kolona NULL yazilmasin.
            if ($value === null && isset($columns[$column]) && !$columns[$column]) {
                $value = '';
            }
            $sets[] = "{$column} = :{$column}";
            $params[':' . $column] = $value;
        }
        $pdo->prepare('UPDATE dbo.kullanici SET ' . implode(', ', $sets) . ' WHERE id = :id AND yetki = 2')->execute($params);

        $after = $this->fetchOwner($pdo, $ownerId);
        $changes = [];
        foreach (['name' => 'Ad soyad', 'phone' => 'Telefon', 'email' => 'E-posta', 'address' => 'Adres', 'aktif' => 'Aktif'] as $key => $label) {
            if ((string) ($before[$key] ?? '') !== (string) ($after[$key] ?? '')) {
                $changes[] = sprintf('%s: %s -> %s', $label, (string) ($before[$key] ?? ''), (string) ($after[$key] ?? ''));
            }
        }
        $this->writeLog($pdo, 'ev_sahibi_guncelle', $ownerId, sprintf(
            'Ev sahibi güncellendi: %s #%d%s',
            (string) $after['name'],
            $ownerId,
            $changes !== [] ? ' (' . implode('; ', $changes) . ')' : ''
        ));

        $this->response->success(['homeowner' => $after]);
    }

    /**
     * Ev sahibini pasife alir (aktif = 0). Kayit silinmez: villalar, banka hesaplari ve eski rezervasyonlarin
     * BTrans IBAN'i bu id'ye bakar. Bagli (silinmemis) villasi varsa yapilmaz; once villalar ayrilmali.
     *
     * @Post("delete")
     * @body ownerId int required Paneldeki ev sahibi id'si
     */
    public function delete(): void
    {
        $ownerId = $this->bodyId('ownerId');
        $pdo = $this->db->pdo();
        $owner = $this->requireOwner($pdo, $ownerId);

        if (!isset($this->kullaniciColumns($pdo)['aktif'])) {
            throw new HttpException('Bu sitede kullanici.aktif kolonu yok; ev sahibi pasife alınamaz.', 'VALIDATION', 422);
        }

        $stmt = $pdo->prepare($this->homesSelectSql($pdo, 'TRY_CONVERT(int, homes.evsahibi) = :ownerId', 'homes.id'));
        $stmt->bindValue(':ownerId', $ownerId, PDO::PARAM_INT);
        $stmt->execute();
        $villas = $stmt->fetchAll(PDO::FETCH_ASSOC);
        if ($villas !== []) {
            throw new HttpException(sprintf(
                'Ev sahibine bağlı %d villa var (%s). Önce villaları ayırın.',
                count($villas),
                implode(', ', array_map(function (array $row): string {
                    return trim((string) ($row['baslik'] ?? ''));
                }, array_slice($villas, 0, 5)))
            ), 'VALIDATION', 422);
        }

        if ((int) ($owner['aktif'] ?? 0) !== 0) {
            $pdo->prepare('UPDATE dbo.kullanici SET aktif = 0 WHERE id = :id AND yetki = 2')->execute([':id' => $ownerId]);
            $this->writeLog($pdo, 'ev_sahibi_pasif', $ownerId, sprintf('Ev sahibi pasife alındı: %s #%d', (string) $owner['name'], $ownerId));
        }

        $this->response->success(['deactivated' => true, 'homeowner' => $this->fetchOwner($pdo, $ownerId)]);
    }

    /**
     * Iki ev sahibini birlestirir (Natsisa musteri birlestirme). Kaynagin villalari (homes.evsahibi) ve banka hesaplari
     * (hesaplar.kullanici; hesap id'si degismez, BTrans IBAN baglantisi korunur) hedefe gecer, hedefte bos olan iletisim /
     * fatura alanlari kaynaktan dolar, kaynak pasife alinir. Kayit silinmez. Tekrar cagrilirsa zarari olmaz.
     *
     * @Post("merge")
     * @body sourceOwnerId int required Birlestirilen (pasife alinacak) ev sahibi id'si
     * @body targetOwnerId int required Kalan ev sahibi id'si
     */
    public function merge(): void
    {
        $sourceId = $this->bodyId('sourceOwnerId');
        $targetId = $this->bodyId('targetOwnerId');
        if ($sourceId === $targetId) {
            throw new HttpException('Aynı ev sahibi birleştirilemez.', 'VALIDATION', 422);
        }
        $pdo = $this->db->pdo();
        $source = $this->requireOwner($pdo, $sourceId);
        $target = $this->requireOwner($pdo, $targetId);
        $columns = $this->kullaniciColumns($pdo);
        $hasAccounts = $this->tableExists($pdo, 'hesaplar');

        $pdo->beginTransaction();
        try {
            $stmt = $pdo->prepare('SELECT id, baslik FROM homes WITH (UPDLOCK) WHERE TRY_CONVERT(int, evsahibi) = :ownerId ORDER BY id');
            $stmt->bindValue(':ownerId', $sourceId, PDO::PARAM_INT);
            $stmt->execute();
            $villas = $stmt->fetchAll(PDO::FETCH_ASSOC);
            $update = $pdo->prepare('UPDATE homes SET evsahibi = :ownerId WHERE id = :id');
            foreach ($villas as $villa) {
                $update->bindValue(':ownerId', (string) $targetId);
                $update->bindValue(':id', (int) $villa['id'], PDO::PARAM_INT);
                $update->execute();
            }

            $accountIds = [];
            if ($hasAccounts) {
                $stmt = $pdo->prepare('SELECT id FROM hesaplar WITH (UPDLOCK) WHERE kullanici = :ownerId ORDER BY id');
                $stmt->execute([':ownerId' => $sourceId]);
                $accountIds = array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
                $update = $pdo->prepare('UPDATE hesaplar SET kullanici = :ownerId WHERE id = :id');
                foreach ($accountIds as $accountId) {
                    $update->execute([':ownerId' => $targetId, ':id' => $accountId]);
                }
            }

            // Sadece hedefte bos olan alanlar dolar; dolu alanlar ezilmez. Bu kolonlar her sitede olmayabilir.
            $sets = [];
            foreach (['tel', 'email', 'adres', 'tc', 'vkUnvan', 'vkN'] as $column) {
                if (isset($columns[strtolower($column)])) {
                    $sets[] = "t.{$column} = CASE WHEN LTRIM(RTRIM(ISNULL(CONVERT(nvarchar(max), t.{$column}), N''))) = N'' THEN s.{$column} ELSE t.{$column} END";
                }
            }
            if (isset($columns['aktif'])) {
                $sets[] = 't.aktif = CASE WHEN ISNULL(s.aktif, 0) = 1 THEN 1 ELSE t.aktif END';
            }
            if ($sets !== []) {
                $pdo->prepare('UPDATE t SET ' . implode(', ', $sets)
                    . ' FROM dbo.kullanici t INNER JOIN dbo.kullanici s ON s.id = :sourceId WHERE t.id = :targetId AND t.yetki = 2')
                    ->execute([':sourceId' => $sourceId, ':targetId' => $targetId]);
            }
            if (isset($columns['aktif'])) {
                $pdo->prepare('UPDATE dbo.kullanici SET aktif = 0 WHERE id = :id AND yetki = 2')->execute([':id' => $sourceId]);
            }
            $pdo->commit();
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }

        // Villa bazli kayit: gerekirse hangi villanin kimden geldigi buradan bulunur.
        foreach ($villas as $villa) {
            $this->writeLog($pdo, 'ev_sahibi_villa_bagla', (int) $villa['id'], sprintf(
                'Villa ev sahibine bağlandı: %s -> %s #%d (önceki ev sahibi: %s #%d, birleştirme)',
                trim((string) ($villa['baslik'] ?? '')),
                (string) $target['name'],
                $targetId,
                (string) $source['name'],
                $sourceId
            ));
        }
        $this->writeLog($pdo, 'ev_sahibi_birlestir', $targetId, sprintf(
            'Ev sahibi birleştirildi: %s #%d -> %s #%d (%d villa, banka hesapları: %s)',
            (string) $source['name'],
            $sourceId,
            (string) $target['name'],
            $targetId,
            count($villas),
            $accountIds !== [] ? '#' . implode(', #', $accountIds) : '-'
        ));

        $this->response->success([
            'homeowner' => $this->fetchOwner($pdo, $targetId),
            'movedVillaCount' => count($villas),
            'movedAccountCount' => count($accountIds),
        ]);
    }

    /** Eslesme puanlari: kesin kimlik alanlari yuksek, isim gibi tekrar edebilen alanlar dusuk. */
    private const MATCH_WEIGHTS = [
        'tc' => 40,
        'vkn' => 40,
        'iban' => 40,
        'tel' => 30,
        'email' => 20,
        'adSoyad' => 20,
        'soyad' => 5,
        'unvan' => 15,
    ];

    private const MATCH_LABELS = [
        'tc' => 'TC kimlik no',
        'vkn' => 'VKN',
        'iban' => 'IBAN',
        'tel' => 'Telefon',
        'email' => 'E-posta',
        'adSoyad' => 'Ad soyad',
        'soyad' => 'Soyad',
        'unvan' => 'Unvan',
    ];

    /** Otomatik secim: en az MATCH_MIN puan ve ikinciden en az MATCH_LEAD fark. */
    private const MATCH_MIN = 50;
    private const MATCH_LEAD = 20;

    /** @var array<string,bool> */
    private $homesColumnCache = [];

    /**
     * Natsisa kisisine en cok benzeyen ev sahiplerini puanla doner (ilk 5). Bos alanlar puan almaz, ceza da almaz.
     * Tek ve acik farkla onde olan aday selectedId olarak doner; degilse kullanici adaylardan secer.
     *
     * @Post("match")
     * @body ad string Ad
     * @body soyad string Soyad
     * @body tel string Telefon
     * @body email string E-posta
     * @body tc string TC kimlik no
     * @body vkn string Vergi kimlik no
     * @body unvan string Firma unvani
     * @body iban string IBAN
     */
    public function match(): void
    {
        $pdo = $this->db->pdo();
        $columns = $this->kullaniciColumns($pdo);

        $input = $this->matchKeys([
            'ad' => (string) $this->inputAny(['ad', 'name'], ''),
            'soyad' => (string) $this->inputAny(['soyad', 'surname'], ''),
            'tel' => (string) $this->inputAny(['tel', 'phone'], ''),
            'email' => (string) $this->inputAny(['email'], ''),
            'tc' => (string) $this->inputAny(['tc', 'identityNumber'], ''),
            'vkn' => (string) $this->inputAny(['vkn', 'taxNumber'], ''),
            'unvan' => (string) $this->inputAny(['unvan', 'companyTitle'], ''),
            'iban' => (string) $this->inputAny(['iban'], ''),
        ]);

        // tc / vkUnvan / vkN / email / aktif her sitenin kullanici tablosunda olmayabilir.
        $select = ['k.id', 'k.ad', 'k.soyad', 'k.tel'];
        foreach (['email' => 'email', 'tc' => 'tc', 'vkunvan' => 'vkUnvan', 'vkn' => 'vkN', 'aktif' => 'aktif'] as $lower => $column) {
            $select[] = isset($columns[$lower]) ? "k.{$column}" : "NULL AS {$column}";
        }
        // IBAN: ev sahibinin tum banka hesaplari (hesaplar.kullanici); STRING_AGG yerine FOR XML (eski SQL Server).
        $ibanSql = $this->tableExists($pdo, 'hesaplar')
            ? "STUFF((SELECT ',' + CONVERT(nvarchar(64), h.iban) FROM hesaplar h WHERE h.kullanici = k.id FOR XML PATH('')), 1, 1, '')"
            : 'NULL';
        $stmt = $pdo->query('SELECT ' . implode(', ', $select) . ", {$ibanSql} AS ibanlar FROM dbo.kullanici k WHERE k.yetki = 2");

        $candidates = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $owner = $this->matchKeys([
                'ad' => (string) ($row['ad'] ?? ''),
                'soyad' => (string) ($row['soyad'] ?? ''),
                'tel' => (string) ($row['tel'] ?? ''),
                'email' => (string) ($row['email'] ?? ''),
                'tc' => (string) ($row['tc'] ?? ''),
                'vkn' => (string) ($row['vkN'] ?? ''),
                'unvan' => (string) ($row['vkUnvan'] ?? ''),
                'iban' => '',
            ]);
            $ibans = [];
            foreach (explode(',', (string) ($row['ibanlar'] ?? '')) as $iban) {
                $key = $this->ibanKey($iban);
                if ($key !== '') {
                    $ibans[] = $key;
                }
            }

            $matched = [];
            foreach (['tc', 'vkn', 'tel', 'email', 'unvan'] as $field) {
                if ($input[$field] !== '' && $input[$field] === $owner[$field]) {
                    $matched[] = $field;
                }
            }
            if ($input['iban'] !== '' && in_array($input['iban'], $ibans, true)) {
                $matched[] = 'iban';
            }
            if ($input['adSoyad'] !== '' && $input['adSoyad'] === $owner['adSoyad']) {
                $matched[] = 'adSoyad';
            } elseif ($input['soyad'] !== '' && $input['soyad'] === $owner['soyad']) {
                $matched[] = 'soyad';
            }
            if ($matched === []) {
                continue;
            }

            $score = 0;
            foreach ($matched as $field) {
                $score += self::MATCH_WEIGHTS[$field];
            }
            $candidates[] = [
                'id' => (int) $row['id'],
                'name' => $this->cleanName(trim((string) ($row['ad'] ?? '')) . ' ' . trim((string) ($row['soyad'] ?? ''))),
                'phone' => trim((string) ($row['tel'] ?? '')),
                'email' => trim((string) ($row['email'] ?? '')),
                'aktif' => (int) ($row['aktif'] ?? 0),
                'score' => $score,
                'matched' => array_map(function (string $field): array {
                    return ['field' => $field, 'label' => self::MATCH_LABELS[$field]];
                }, $matched),
            ];
        }

        usort($candidates, function (array $a, array $b): int {
            return ($b['score'] <=> $a['score']) ?: ($b['id'] <=> $a['id']);
        });
        $candidates = array_slice($candidates, 0, 5);

        $selectedId = null;
        if ($candidates !== [] && $candidates[0]['score'] >= self::MATCH_MIN
            && (!isset($candidates[1]) || $candidates[0]['score'] - $candidates[1]['score'] >= self::MATCH_LEAD)) {
            $selectedId = $candidates[0]['id'];
        }

        $this->response->success([
            'candidates' => $candidates,
            'selectedId' => $selectedId,
            'rules' => ['weights' => self::MATCH_WEIGHTS, 'min' => self::MATCH_MIN, 'lead' => self::MATCH_LEAD],
        ]);
    }

    /**
     * Ev sahibi ve ona bagli villalar (homes.evsahibi = ownerId, silinmis villalar haric).
     *
     * @Get("villas")
     * @query ownerId int required Paneldeki ev sahibi id'si (kullanici.id)
     */
    public function villas(): void
    {
        $ownerId = $this->queryId('ownerId');
        $pdo = $this->db->pdo();
        $owner = $this->requireOwner($pdo, $ownerId);

        $stmt = $pdo->prepare($this->homesSelectSql($pdo, 'TRY_CONVERT(int, homes.evsahibi) = :ownerId', 'homes.baslik, homes.id'));
        $stmt->bindValue(':ownerId', $ownerId, PDO::PARAM_INT);
        $stmt->execute();

        $this->response->success([
            'owner' => $owner,
            'villas' => array_map([$this, 'villaRow'], $stmt->fetchAll(PDO::FETCH_ASSOC)),
        ]);
    }

    /**
     * Ev sahibine baglanabilecek villalar: ad veya kodla arama, sayfali. Su anki ev sahibi de doner.
     * hasMore: sonraki sayfada villa var mi (toplam sayilmaz).
     *
     * @Get("villa-options")
     * @query q string Villa adi veya kodu
     * @query page int Sayfa (varsayilan 1)
     * @query perPage int Sayfa boyutu (varsayilan 30, en fazla 50)
     */
    public function villaOptions(): void
    {
        $pdo = $this->db->pdo();
        $q = trim((string) $this->request->query('q', ''));
        $page = min(10000, max(1, (int) $this->request->query('page', 1)));
        $perPage = min(50, max(1, (int) $this->request->query('perPage', 30)));
        $hasCode = $this->hasHomesColumn($pdo, 'evkodu');
        $where = '1 = 1';
        if ($q !== '') {
            $where = $hasCode ? '(homes.baslik LIKE :q OR homes.evkodu LIKE :q2)' : 'homes.baslik LIKE :q';
        }
        $stmt = $pdo->prepare($this->homesSelectSql($pdo, $where, sprintf(
            'homes.baslik, homes.id OFFSET %d ROWS FETCH NEXT %d ROWS ONLY',
            ($page - 1) * $perPage,
            $perPage + 1
        )));
        if ($q !== '') {
            $like = '%' . str_replace(['[', '%', '_'], ['[[]', '[%]', '[_]'], $q) . '%';
            $stmt->bindValue(':q', $like);
            if ($hasCode) {
                $stmt->bindValue(':q2', $like);
            }
        }
        $stmt->execute();
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $this->response->success([
            'villas' => array_map([$this, 'villaRow'], array_slice($rows, 0, $perPage)),
            'page' => $page,
            'perPage' => $perPage,
            'hasMore' => count($rows) > $perPage,
        ]);
    }

    /**
     * Villayi ev sahibine baglar (panel profil.asp "Yeni Villa Ekle": homes.evsahibi = ownerId).
     * Villa baska bir ev sahibine bagliysa force verilmeden degistirilmez: assigned = false ve conflict doner.
     *
     * @Post("assign")
     * @body ownerId int required Paneldeki ev sahibi id'si
     * @body homesId int required Villa id'si
     * @body force bool Baska ev sahibine bagliysa yine de degistir
     */
    public function assign(): void
    {
        $ownerId = $this->bodyId('ownerId');
        $homesId = $this->bodyId('homesId');
        $force = filter_var($this->request->input('force', false), FILTER_VALIDATE_BOOLEAN);
        $pdo = $this->db->pdo();
        $owner = $this->requireOwner($pdo, $ownerId);
        $home = $this->requireHome($pdo, $homesId);

        $currentId = (int) ($home['evsahibi_id'] ?? 0);
        if ($currentId === $ownerId) {
            $this->response->success(['assigned' => true, 'unchanged' => true, 'villa' => $this->villaRow($home)]);
            return;
        }
        if ($currentId > 0 && !$force) {
            $this->response->success([
                'assigned' => false,
                'conflict' => ['ownerId' => $currentId, 'ownerName' => trim((string) ($home['evsahibi_adi'] ?? ''))],
                'villa' => $this->villaRow($home),
            ]);
            return;
        }

        $stmt = $pdo->prepare('UPDATE homes SET evsahibi = :ownerId WHERE id = :id');
        $stmt->bindValue(':ownerId', (string) $ownerId);
        $stmt->bindValue(':id', $homesId, PDO::PARAM_INT);
        $stmt->execute();

        $previous = $currentId > 0
            ? sprintf(' (önceki ev sahibi: %s #%d)', trim((string) ($home['evsahibi_adi'] ?? '')), $currentId)
            : '';
        $this->writeLog($pdo, 'ev_sahibi_villa_bagla', $homesId, sprintf(
            'Villa ev sahibine bağlandı: %s -> %s #%d%s',
            trim((string) ($home['baslik'] ?? '')),
            (string) $owner['name'],
            $ownerId,
            $previous
        ));

        $this->response->success(['assigned' => true, 'villa' => $this->villaRow($this->requireHome($pdo, $homesId))]);
    }

    /**
     * Villayi ev sahibinden ayirir (panel sil.asp ev_kaldir: homes.evsahibi = 0). Villa silinmez.
     * Sadece villa hala bu ev sahibine bagliysa yapilir.
     *
     * @Post("unassign")
     * @body ownerId int required Paneldeki ev sahibi id'si
     * @body homesId int required Villa id'si
     */
    public function unassign(): void
    {
        $ownerId = $this->bodyId('ownerId');
        $homesId = $this->bodyId('homesId');
        $pdo = $this->db->pdo();
        $owner = $this->requireOwner($pdo, $ownerId);
        $home = $this->requireHome($pdo, $homesId);

        if ((int) ($home['evsahibi_id'] ?? 0) !== $ownerId) {
            throw new HttpException('Bu villa artık bu ev sahibine bağlı değil.', 'VALIDATION', 422);
        }

        $stmt = $pdo->prepare("UPDATE homes SET evsahibi = '0' WHERE id = :id");
        $stmt->bindValue(':id', $homesId, PDO::PARAM_INT);
        $stmt->execute();

        $this->writeLog($pdo, 'ev_sahibi_villa_ayir', $homesId, sprintf(
            'Villa ev sahibinden ayrıldı: %s (%s #%d)',
            trim((string) ($home['baslik'] ?? '')),
            (string) $owner['name'],
            $ownerId
        ));

        $this->response->success(['unassigned' => true]);
    }

    /** Ev sahibi hesap alanlari (panel yeni_hesap_ekle.asp, cat <> 0): body anahtari => [kolon, en fazla uzunluk]. */
    private const OWNER_ACCOUNT_FIELDS = [
        'banka' => ['banka', 150],
        'hesapAdi' => ['hesap_adi', 200],
        'sube' => ['sube', 150],
        'subeKodu' => ['sube_kod', 50],
        'hesapNo' => ['hesap_no', 50],
        'iban' => ['iban', 34],
    ];

    /**
     * Ev sahibinin banka hesaplari (panel profil.asp / hesaplar.asp?id=). usedInBtrans: kac rezervasyonun BTrans
     * "odemenin yapildigi IBAN" alaninda (kayitlar.btrans_iban) bu hesap secili.
     *
     * @Get("bank-accounts")
     * @query ownerId int required Paneldeki ev sahibi id'si
     */
    public function bankAccounts(): void
    {
        $ownerId = $this->queryId('ownerId');
        $pdo = $this->db->pdo();
        $this->requireOwner($pdo, $ownerId);

        $this->response->success([
            'accounts' => $this->ownerAccounts($pdo, $ownerId),
            'fields' => array_keys($this->ownerAccountColumns($pdo)),
        ]);
    }

    /**
     * Ev sahibine banka hesabi ekler (id bos/0) veya gunceller. IBAN bosluksuz buyuk harf kaydedilir;
     * TR IBAN 26 karakter olmali. Silme yok: eski rezervasyonlarin BTrans IBAN'i hesap id'sine bakar.
     *
     * @Post("bank-accounts/save")
     * @body ownerId int required Paneldeki ev sahibi id'si
     * @body id int Guncellenecek hesap (bos = yeni)
     * @body banka string Banka adi
     * @body hesapAdi string Hesap sahibi
     * @body sube string Sube
     * @body subeKodu string Sube kodu
     * @body hesapNo string Hesap no
     * @body iban string IBAN
     */
    public function saveBankAccount(): void
    {
        $ownerId = $this->bodyId('ownerId');
        $rawId = $this->request->input('id', 0);
        $accountId = $rawId === null || $rawId === '' || (int) $rawId === 0 ? 0 : $this->validId($rawId);
        $pdo = $this->db->pdo();
        $owner = $this->requireOwner($pdo, $ownerId);
        $columns = $this->ownerAccountColumns($pdo);

        $values = [];
        foreach ($columns as $key => $column) {
            if (!array_key_exists($key, $this->request->json())) {
                continue;
            }
            $value = trim((string) preg_replace('/\s+/u', ' ', (string) $this->request->input($key, '')));
            if ($key === 'iban') {
                $value = $this->cleanIban($value);
            }
            $max = self::OWNER_ACCOUNT_FIELDS[$key][1];
            if (mb_strlen($value, 'UTF-8') > $max) {
                throw new HttpException(sprintf('%s en fazla %d karakter olabilir.', $key, $max), 'VALIDATION', 422);
            }
            $values[$column] = $value;
        }
        if (($values['banka'] ?? '') === '' && ($values['iban'] ?? '') === '' && $accountId === 0) {
            throw new HttpException('Banka adı veya IBAN girilmeli.', 'VALIDATION', 422);
        }

        if ($accountId > 0) {
            $stmt = $pdo->prepare('SELECT id FROM hesaplar WHERE id = :id AND kullanici = :ownerId');
            $stmt->execute([':id' => $accountId, ':ownerId' => $ownerId]);
            if ($stmt->fetchColumn() === false) {
                throw new HttpException('Banka hesabı bu ev sahibine ait değil.', 'NOT_FOUND', 404);
            }
            if ($values !== []) {
                $sets = [];
                $params = [':id' => $accountId];
                foreach ($values as $column => $value) {
                    $sets[] = "{$column} = :{$column}";
                    $params[':' . $column] = $value;
                }
                $pdo->prepare('UPDATE hesaplar SET ' . implode(', ', $sets) . ' WHERE id = :id')->execute($params);
            }
            $message = 'Ev sahibi banka hesabı güncellendi';
        } else {
            $accountId = $this->insertOwnerAccount($pdo, $ownerId, $values);
            $message = 'Ev sahibine banka hesabı eklendi';
        }

        $this->writeLog($pdo, 'ev_sahibi_banka_hesabi', $accountId, sprintf(
            '%s: %s #%d, hesap #%d (%s %s)',
            $message,
            (string) $owner['name'],
            $ownerId,
            $accountId,
            (string) ($values['banka'] ?? ''),
            (string) ($values['iban'] ?? '')
        ));

        $this->response->success([
            'id' => $accountId,
            'accounts' => $this->ownerAccounts($pdo, $ownerId),
        ]);
    }

    /**
     * Ev sahibine yeni hesap satiri ekler (sira sonda, aktif).
     *
     * @param array<string,mixed> $values kolon => deger
     */
    private function insertOwnerAccount(PDO $pdo, int $ownerId, array $values): int
    {
        $tableColumns = $this->tableColumns($pdo, 'hesaplar');
        $values['kullanici'] = $ownerId;
        if (in_array('aktif', $tableColumns, true)) {
            $values['aktif'] = 1;
        }
        if (in_array('siralama', $tableColumns, true)) {
            $stmt = $pdo->prepare('SELECT ISNULL(MAX(TRY_CONVERT(int, siralama)), 0) + 1 FROM hesaplar WHERE kullanici = :ownerId');
            $stmt->execute([':ownerId' => $ownerId]);
            $values['siralama'] = (int) $stmt->fetchColumn();
        }

        return $this->insertRow($pdo, 'hesaplar', $values);
    }

    /** IBAN'i bosluksuz buyuk harfe cevirir; gecersizse VALIDATION firlatir (bos deger gecerli). */
    private function cleanIban(string $iban): string
    {
        $iban = strtoupper((string) preg_replace('/\s+/', '', $iban));
        if ($iban !== '' && !preg_match('/^[A-Z]{2}[0-9]{2}[A-Z0-9]{10,30}$/', $iban)) {
            throw new HttpException('IBAN geçersiz.', 'VALIDATION', 422);
        }
        if (strpos($iban, 'TR') === 0 && strlen($iban) !== 26) {
            throw new HttpException('TR IBAN 26 karakter olmalı.', 'VALIDATION', 422);
        }

        return $iban;
    }

    /**
     * Bu kurulumda olan ev sahibi hesap kolonlari: body anahtari => kolon.
     *
     * @return array<string,string>
     */
    private function ownerAccountColumns(PDO $pdo): array
    {
        $tableColumns = $this->tableColumns($pdo, 'hesaplar');
        $result = [];
        foreach (self::OWNER_ACCOUNT_FIELDS as $key => $def) {
            if (in_array($def[0], $tableColumns, true)) {
                $result[$key] = $def[0];
            }
        }

        return $result;
    }

    /**
     * @return array<int,array<string,mixed>>
     */
    private function ownerAccounts(PDO $pdo, int $ownerId): array
    {
        if (!$this->tableExists($pdo, 'hesaplar')) {
            return [];
        }
        $columns = $this->ownerAccountColumns($pdo);
        $tableColumns = $this->tableColumns($pdo, 'hesaplar');
        $order = in_array('siralama', $tableColumns, true) ? 'TRY_CONVERT(int, h.siralama), h.id' : 'h.id';
        $usedSql = $this->hasKayitlarColumn($pdo, 'btrans_iban')
            ? '(SELECT COUNT(*) FROM kayitlar k WHERE k.btrans_iban = CONVERT(nvarchar(20), h.id))'
            : '0';
        $select = ['h.id', "{$usedSql} AS used_in_btrans"];
        foreach ($columns as $column) {
            $select[] = "h.{$column}";
        }
        $stmt = $pdo->prepare('SELECT ' . implode(', ', $select) . " FROM hesaplar h WHERE h.kullanici = :ownerId ORDER BY {$order}");
        $stmt->execute([':ownerId' => $ownerId]);

        $accounts = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $account = ['id' => (int) $row['id'], 'usedInBtrans' => (int) ($row['used_in_btrans'] ?? 0)];
            foreach (self::OWNER_ACCOUNT_FIELDS as $key => $def) {
                $account[$key] = trim((string) ($row[$def[0]] ?? ''));
            }
            $accounts[] = $account;
        }

        return $accounts;
    }

    private function hasKayitlarColumn(PDO $pdo, string $column): bool
    {
        return in_array(strtolower($column), $this->tableColumns($pdo, 'kayitlar'), true);
    }

    /**
     * Karsilastirma anahtarlari: telefon son 10 hane, isim/unvan Turkce harfsiz ve bosluksuz,
     * TC 11 / VKN 10 hane, IBAN bosluksuz buyuk harf. Gecersiz/kisa degerler bos sayilir (puan almaz).
     *
     * @param array<string,string> $raw
     * @return array<string,string>
     */
    private function matchKeys(array $raw): array
    {
        $ad = $this->textKey($raw['ad']);
        $soyad = $this->textKey($raw['soyad']);
        $email = mb_strtolower(trim($raw['email']), 'UTF-8');
        $tc = (string) preg_replace('/\D+/', '', $raw['tc']);
        $vkn = (string) preg_replace('/\D+/', '', $raw['vkn']);
        $unvan = $this->textKey($raw['unvan']);

        return [
            'adSoyad' => $ad !== '' ? $ad . $soyad : '',
            'soyad' => strlen($soyad) >= 2 ? $soyad : '',
            'tel' => $this->phoneKey($raw['tel']),
            'email' => strpos($email, '@') !== false ? $email : '',
            'tc' => strlen($tc) === 11 ? $tc : '',
            'vkn' => strlen($vkn) === 10 ? $vkn : '',
            'unvan' => strlen($unvan) >= 3 ? $unvan : '',
            'iban' => $this->ibanKey($raw['iban']),
        ];
    }

    private function textKey(string $value): string
    {
        $value = strtr(trim($value), [
            'İ' => 'i', 'I' => 'i', 'ı' => 'i', 'Ş' => 's', 'ş' => 's', 'Ğ' => 'g', 'ğ' => 'g',
            'Ü' => 'u', 'ü' => 'u', 'Ö' => 'o', 'ö' => 'o', 'Ç' => 'c', 'ç' => 'c',
            'Â' => 'a', 'â' => 'a', 'Î' => 'i', 'î' => 'i', 'Û' => 'u', 'û' => 'u',
        ]);

        return (string) preg_replace('/[^a-z0-9]+/', '', mb_strtolower($value, 'UTF-8'));
    }

    private function ibanKey(string $iban): string
    {
        $key = strtoupper((string) preg_replace('/[^A-Za-z0-9]+/', '', $iban));

        return strlen($key) >= 15 ? $key : '';
    }

    /**
     * @return array<string,mixed>
     */
    private function requireOwner(PDO $pdo, int $ownerId): array
    {
        $stmt = $pdo->prepare('SELECT id FROM dbo.kullanici WHERE id = :id AND yetki = 2');
        $stmt->bindValue(':id', $ownerId, PDO::PARAM_INT);
        $stmt->execute();
        if ($stmt->fetchColumn() === false) {
            throw new HttpException('Ev sahibi bulunamadı.', 'NOT_FOUND', 404);
        }

        return $this->fetchOwner($pdo, $ownerId);
    }

    /**
     * @return array<string,mixed>
     */
    private function requireHome(PDO $pdo, int $homesId): array
    {
        $stmt = $pdo->prepare($this->homesSelectSql($pdo, 'homes.id = :id', 'homes.id'));
        $stmt->bindValue(':id', $homesId, PDO::PARAM_INT);
        $stmt->execute();
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            throw new HttpException('Villa bulunamadı.', 'NOT_FOUND', 404);
        }

        return $row;
    }

    /** Villa sorgusu: kod/resim/aktif/bolge/kapasite kolonlari her kurulumda olmayabilir; silinmis villalar (isDeleted) gelmez. */
    private function homesSelectSql(PDO $pdo, string $where, string $orderBy): string
    {
        $code = $this->hasHomesColumn($pdo, 'evkodu') ? 'homes.evkodu' : "N''";
        $image = $this->hasHomesColumn($pdo, 'resim') ? 'homes.resim' : "N''";
        $active = $this->hasHomesColumn($pdo, 'aktif') ? 'homes.aktif' : 'NULL';
        if ($this->hasHomesColumn($pdo, 'isdeleted')) {
            $where = "({$where}) AND ISNULL(homes.isDeleted, 0) = 0";
        }
        // Bolge: "Ilce / Mahalle" gibi ust bolge + bolge.
        $hasRegion = $this->hasHomesColumn($pdo, 'emlak_bolgesi');
        $region = $hasRegion ? 'bolge.baslik AS bolge, ust_bolge.baslik AS ust_bolge' : 'NULL AS bolge, NULL AS ust_bolge';
        $regionJoin = $hasRegion
            ? 'LEFT JOIN destinations bolge ON bolge.id = TRY_CONVERT(int, homes.emlak_bolgesi)
                LEFT JOIN destinations ust_bolge ON ust_bolge.id = TRY_CONVERT(int, bolge.cat)'
            : '';
        $details = [];
        foreach (['kisi', 'yatak_odasi', 'banyo'] as $column) {
            $details[] = ($this->hasHomesColumn($pdo, $column) ? "homes.{$column}" : 'NULL') . " AS {$column}";
        }
        $detailSql = implode(', ', $details);

        return "SELECT homes.id, homes.baslik, {$code} AS evkodu, {$image} AS resim, {$active} AS aktif,
                       {$region}, {$detailSql},
                       ISNULL(TRY_CONVERT(int, homes.evsahibi), 0) AS evsahibi_id,
                       LTRIM(RTRIM(ISNULL(es.ad, N'') + N' ' + ISNULL(es.soyad, N''))) AS evsahibi_adi
                FROM homes
                LEFT JOIN dbo.kullanici es ON es.id = TRY_CONVERT(int, homes.evsahibi) AND TRY_CONVERT(int, homes.evsahibi) > 0
                {$regionJoin}
                WHERE {$where}
                ORDER BY {$orderBy}";
    }

    /**
     * @param array<string,mixed> $row
     * @return array<string,mixed>
     */
    private function villaRow(array $row): array
    {
        $id = (int) ($row['id'] ?? 0);
        $images = array_values(array_filter(array_map('trim', explode(',', (string) ($row['resim'] ?? '')))));
        $ownerId = (int) ($row['evsahibi_id'] ?? 0);

        return [
            'id' => $id,
            'title' => trim((string) ($row['baslik'] ?? '')),
            'code' => trim((string) ($row['evkodu'] ?? '')),
            'image' => $images !== [] ? Uploads::homeImageBase($this->imageBase(), $id, $this->app) . $images[0] : null,
            'active' => ($row['aktif'] ?? null) === null ? null : (int) $row['aktif'] === 1,
            'ownerId' => $ownerId > 0 ? $ownerId : null,
            'ownerName' => $ownerId > 0 ? trim((string) ($row['evsahibi_adi'] ?? '')) : null,
            'region' => implode(' / ', array_filter([trim((string) ($row['ust_bolge'] ?? '')), trim((string) ($row['bolge'] ?? ''))], 'strlen')),
            'capacity' => (int) ($row['kisi'] ?? 0) ?: null,
            'bedrooms' => (int) ($row['yatak_odasi'] ?? 0) ?: null,
            'bathrooms' => (int) ($row['banyo'] ?? 0) ?: null,
        ];
    }

    private function hasHomesColumn(PDO $pdo, string $column): bool
    {
        if ($this->homesColumnCache === []) {
            foreach ($this->tableColumns($pdo, 'homes') as $name) {
                $this->homesColumnCache[$name] = true;
            }
        }

        return isset($this->homesColumnCache[strtolower($column)]);
    }

    private function tableExists(PDO $pdo, string $table): bool
    {
        $stmt = $pdo->prepare("SELECT CASE WHEN OBJECT_ID(:t, 'U') IS NULL THEN 0 ELSE 1 END");
        $stmt->bindValue(':t', 'dbo.' . $table);
        $stmt->execute();

        return (int) $stmt->fetchColumn() === 1;
    }

    /**
     * kullanici_log_kaydi'na yazar (KtPriceSettingsController ile ayni yapi). Log yazilamazsa islem bozulmaz.
     */
    private function writeLog(PDO $pdo, string $islm, int $homesId, string $message): void
    {
        try {
            $userName = mb_substr(trim((string) preg_replace('/\s+/u', ' ', (string) $this->request->input('kullanici_adi', ''))), 0, 100);
            $natsisaUserId = max(0, (int) $this->request->input('natsisa_kullanici_id', 0));
            $params = [$islm, (string) $homesId, $message, (int) $this->request->input('kullanici_id', 0)];

            $check = $pdo->prepare('SELECT COL_LENGTH(?, ?)');
            $check->execute(['dbo.kullanici_log_kaydi', 'degisiklikler']);
            if ($check->fetchColumn() !== null) {
                $details = json_encode([
                    'kaynak' => $natsisaUserId > 0 || $userName !== '' ? 'natsisa' : 'api',
                    'kullaniciAdi' => $userName,
                    'natsisaKullaniciId' => $natsisaUserId,
                    'islem' => $islm,
                ], JSON_UNESCAPED_UNICODE);
                $params[] = $details === false ? null : $details;
                $insert = $pdo->prepare('INSERT INTO kullanici_log_kaydi (islm, islm_id, aciklama, kullanici_id, degisiklikler) VALUES (?, ?, ?, ?, ?)');
            } else {
                $insert = $pdo->prepare('INSERT INTO kullanici_log_kaydi (islm, islm_id, aciklama, kullanici_id) VALUES (?, ?, ?, ?)');
            }
            $insert->execute($params);
        } catch (\Throwable $e) {
            // Log yazilamazsa villa islemi geri alinmaz.
        }
    }

    /**
     * dbo.kullanici kolonlari: kolon adi (kucuk harf) -> NULL olabilir mi.
     *
     * @return array<string,bool>
     */
    private function kullaniciColumns(PDO $pdo): array
    {
        $stmt = $pdo->query(
            "SELECT LOWER(COLUMN_NAME) AS name, CASE WHEN IS_NULLABLE = 'YES' THEN 1 ELSE 0 END AS nullable
             FROM INFORMATION_SCHEMA.COLUMNS
             WHERE TABLE_SCHEMA = 'dbo' AND TABLE_NAME = 'kullanici'"
        );
        $columns = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $columns[(string) $row['name']] = (int) $row['nullable'] === 1;
        }

        return $columns;
    }

    /**
     * Ayni telefonlu tum ev sahipleri (onExisting = ask).
     *
     * @return array<int,array<string,mixed>>
     */
    private function findOwnersByPhone(PDO $pdo, string $phoneKey): array
    {
        $stmt = $pdo->query("SELECT id, tel FROM dbo.kullanici WHERE yetki = 2 AND tel IS NOT NULL AND LTRIM(RTRIM(tel)) <> '' ORDER BY id DESC");
        $owners = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            if ($this->phoneKey((string) ($row['tel'] ?? '')) === $phoneKey) {
                $owners[] = $this->fetchOwner($pdo, (int) $row['id']);
            }
        }

        return $owners;
    }

    private function findOwnerByPhone(PDO $pdo, string $phoneKey, int $excludeId = 0): int
    {
        $stmt = $pdo->query("SELECT id, tel FROM dbo.kullanici WHERE yetki = 2 AND tel IS NOT NULL AND LTRIM(RTRIM(tel)) <> '' ORDER BY id DESC");
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            if ((int) $row['id'] !== $excludeId && $this->phoneKey((string) ($row['tel'] ?? '')) === $phoneKey) {
                return (int) $row['id'];
            }
        }

        return 0;
    }

    /**
     * @return array<string,mixed>
     */
    private function fetchOwner(PDO $pdo, int $id): array
    {
        $stmt = $pdo->prepare('SELECT * FROM dbo.kullanici WHERE id = :id');
        $stmt->bindValue(':id', $id, PDO::PARAM_INT);
        $stmt->execute();
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            return ['id' => $id];
        }

        $name = $this->cleanName(trim((string) ($row['ad'] ?? '')) . ' ' . trim((string) ($row['soyad'] ?? '')));

        // ilan formundaki ev_sahipleri listesiyle ayni alanlar (id, title, tokens, phone) + iletisim
        return [
            'id' => (int) $row['id'],
            'title' => $name,
            'tokens' => $name,
            'name' => $name,
            'ad' => trim((string) ($row['ad'] ?? '')),
            'soyad' => trim((string) ($row['soyad'] ?? '')),
            'phone' => trim((string) ($row['tel'] ?? '')),
            'email' => trim((string) ($row['email'] ?? '')),
            'address' => trim((string) ($row['adres'] ?? '')),
            'aktif' => (int) ($row['aktif'] ?? 0),
        ];
    }

    /** Telefon karsilastirma anahtari: son 10 hane (0, 90, +90, 0090 farki yok sayilir). */
    private function phoneKey(string $phone): string
    {
        $digits = (string) preg_replace('/\D+/', '', $phone);

        return strlen($digits) >= 10 ? substr($digits, -10) : '';
    }

    /**
     * @return array{ad:string,soyad:string}
     */
    private function splitName(string $fullName): array
    {
        $parts = array_values(array_filter(preg_split('/\s+/', $this->cleanName($fullName)) ?: [], static function (string $p): bool {
            return $p !== '';
        }));
        if (count($parts) <= 1) {
            return ['ad' => $parts[0] ?? '', 'soyad' => ''];
        }
        $soyad = (string) array_pop($parts);

        return ['ad' => implode(' ', $parts), 'soyad' => $soyad];
    }

    private function cleanName(string $name): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', $name));
    }

    private function hasLetter(string $value): bool
    {
        return preg_match('/\p{L}/u', $value) === 1;
    }

    /**
     * @param string[] $keys
     * @return mixed
     */
    private function inputAny(array $keys, $default = '')
    {
        foreach ($keys as $key) {
            $value = $this->request->query($key, null);
            if ($value !== null) {
                return $value;
            }
            $value = $this->request->input($key, null);
            if ($value !== null) {
                return $value;
            }
        }

        return $default;
    }
}
