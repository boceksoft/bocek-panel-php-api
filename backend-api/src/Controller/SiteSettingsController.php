<?php

declare(strict_types=1);

namespace App\Controller;

use App\Core\HttpException;
use App\Support\LegacySql;
use PDO;

/*
 * Site Ayarları (İçerik Yönetimi): eski panel genel_ayarlar.asp'den sitelerde hâlâ okunan alanlar.
 *   GET  /backend-api/site-settings?site=1          -> { fields:[{key,type,maxLength}], values, modalOptions }
 *   POST /backend-api/site-settings/update?site=1   { <kolon>: <değer>, ... }  (gönderilmeyen alan değişmez)
 * Tablo: genel{dbtable}, ilk satır. Alan anahtarı = genel kolonunun adı (site API'leri bu adlarla okur, ad değişmez).
 * Kolonu olmayan alan okunmaz/yazılmaz ve fields'ta yer almaz (ör. 2. ve 3. ofis sadece bazı sitelerde var).
 * sitemail sadece okunur (değiştirme mail-accounts'ta). Bilerek dışarıda: mail şifresi/smtp (mail-accounts), SMS, ödeme (payment-settings),
 * Gavel ve stopSellMessage (gavel-management), uygulama sürümleri, mesafe cetveli.
 */
final class SiteSettingsController extends Controller
{
    use LegacySql;

    // Ekranda gösterilen kolonlar (sıra ekrandaki sıradır; gruplar frontend'de).
    private const FIELDS = [
        // Firma bilgileri
        'siteadi', 'unvan', 'tursabAcentaAdi', 'domain', 'faturaTitle', 'faturaVergiDairesi', 'faturaVkn',
        // İletişim
        'sitemail', 'rez_tel', 'telefon', 'gsm', 'whatsapp', 'fax', 'calisma', 'adres', 'enlem', 'boylam',
        'ofis', 'ofis2', 'telefon2', 'adres2', 'enlem2', 'boylam2',
        'ofis3', 'telefon3', 'adres3', 'enlem3', 'boylam3',
        // Sosyal medya
        'facebook', 'instagram', 'youtube', 'twitter', 'linkedin', 'tiktok', 'pinterest', 'booking', 'airbnb',
        // Kodlar ve entegrasyonlar
        'google_map_api', 'recaptcha_html', 'recaptcha_secret',
        // Rezervasyon
        'hasar_dep_aciklama', 'StopSell',
        // Anasayfa
        'ModalKey',
    ];

    // Sadece gösterilir, buradan yazılmaz: sitemail aynı zamanda SMTP kullanıcısıdır, mail-accounts yönetir.
    private const READ_ONLY = ['sitemail'];

    private const NUMERIC_TYPES = ['int', 'bigint', 'smallint', 'tinyint', 'decimal', 'numeric', 'float', 'real', 'money', 'smallmoney'];

    /**
     * @Get
     */
    public function index(): void
    {
        $pdo = $this->db->pdo();
        $table = $this->table($pdo);
        $columns = $this->columnInfo($pdo, $table);
        $fields = $this->availableFields($columns);

        $values = [];
        if ($fields !== []) {
            $row = $pdo->query('SELECT TOP 1 * FROM dbo.[' . $table . ']' . $this->orderSql($columns))->fetch(PDO::FETCH_ASSOC) ?: [];
            $lower = [];
            foreach ($row as $key => $value) {
                $lower[$this->lower((string) $key)] = $value;
            }
            foreach ($fields as $field) {
                $raw = $lower[$this->lower($field['key'])] ?? null;
                $values[$field['key']] = $field['type'] === 'bool'
                    ? $this->toBool($raw)
                    : ($raw === null ? '' : trim((string) $raw));
            }
        }

        $hasModal = false;
        foreach ($fields as $field) {
            if ($field['key'] === 'ModalKey') {
                $hasModal = true;
            }
        }

        $this->response->success([
            'fields' => $fields,
            'values' => (object) $values,
            'modalOptions' => $hasModal ? $this->modalOptions($pdo) : [],
        ]);
    }

    /** @Post("update") */
    public function update(): void
    {
        $pdo = $this->db->pdo();
        $table = $this->table($pdo);
        $columns = $this->columnInfo($pdo, $table);
        $fields = $this->availableFields($columns);
        if ($fields === []) {
            throw new HttpException('Bu sitenin genel tablosunda site ayarı kolonu yok.', 'NOT_SUPPORTED', 422);
        }

        $body = $this->request->json();
        $set = [];
        $params = [];
        $modalNew = null;
        $i = 0;
        foreach ($fields as $field) {
            $key = $field['key'];
            if (!array_key_exists($key, $body) || $field['readOnly']) {
                continue;
            }
            $info = $columns[$this->lower($key)];
            $value = $this->normalize($field, $info, $body[$key]);

            if ($key === 'ModalKey') {
                $modalNew = (string) $value;
            }

            $param = ':p' . $i++;
            $set[] = '[' . $info['name'] . '] = ' . $param;
            $params[$param] = $value;
        }

        if ($set === []) {
            throw new HttpException('Güncellenecek alan gönderilmedi.', 'VALIDATION', 422);
        }

        // Eski panel: ModalKey değişince ModalLastUpdated = now() (site popup'ı yeniden gösterir).
        if ($modalNew !== null && isset($columns['modallastupdated'])) {
            $current = $pdo->query('SELECT TOP 1 [' . $columns['modalkey']['name'] . '] FROM dbo.[' . $table . ']' . $this->orderSql($columns))->fetchColumn();
            if (trim((string) $current) !== $modalNew) {
                $set[] = '[' . $columns['modallastupdated']['name'] . '] = GETDATE()';
            }
        }

        $sql = isset($columns['id'])
            ? 'UPDATE dbo.[' . $table . '] SET ' . implode(', ', $set) . ' WHERE id = (SELECT TOP 1 id FROM dbo.[' . $table . '] ORDER BY id)'
            : 'UPDATE TOP (1) dbo.[' . $table . '] SET ' . implode(', ', $set);
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);

        $this->response->success(['message' => 'Site ayarları kaydedildi.']);
    }

    /**
     * Gönderilen değeri kolon tipine göre hazırlar.
     *
     * @param array{key:string,type:string,maxLength:?int,readOnly:bool} $field
     * @param array{name:string,type:string,maxLength:?int,nullable:bool} $info
     * @param mixed $raw
     * @return mixed
     */
    private function normalize(array $field, array $info, $raw)
    {
        if ($field['type'] === 'bool') {
            return filter_var($raw, FILTER_VALIDATE_BOOLEAN) ? 1 : 0;
        }

        if (is_array($raw) || is_object($raw)) {
            throw new HttpException($field['key'] . ' için geçersiz değer.', 'VALIDATION', 422);
        }
        $value = $raw === null ? '' : trim((string) $raw);

        if ($field['type'] === 'number') {
            if ($value === '') {
                return $info['nullable'] ? null : 0;
            }
            $value = str_replace(',', '.', $value);
            if (!is_numeric($value)) {
                throw new HttpException($field['key'] . ' sayısal olmalıdır.', 'VALIDATION', 422);
            }
            return $value;
        }

        if ($info['maxLength'] !== null && $info['maxLength'] > 0 && mb_strlen($value, 'UTF-8') > $info['maxLength']) {
            throw new HttpException($field['key'] . ' en fazla ' . $info['maxLength'] . ' karakter olabilir.', 'VALIDATION', 422);
        }

        return $value;
    }

    // genel{dbtable}; sonek yoksa genel.
    private function table(PDO $pdo): string
    {
        return 'genel' . $this->siteSuffix($pdo);
    }

    /**
     * @param array<string,array{name:string,type:string,maxLength:?int,nullable:bool}> $columns
     * @return array<int,array{key:string,type:string,maxLength:?int,readOnly:bool}>
     */
    private function availableFields(array $columns): array
    {
        $fields = [];
        foreach (self::FIELDS as $key) {
            $info = $columns[$this->lower($key)] ?? null;
            if ($info === null) {
                continue;
            }
            if ($info['type'] === 'bit') {
                $type = 'bool';
            } elseif (in_array($info['type'], self::NUMERIC_TYPES, true)) {
                $type = 'number';
            } else {
                $type = 'text';
            }
            $fields[] = [
                'key' => $key,
                'type' => $type,
                'maxLength' => $type === 'text' ? $info['maxLength'] : null,
                'readOnly' => in_array($key, self::READ_ONLY, true),
            ];
        }

        return $fields;
    }

    /**
     * Kolon bilgileri (küçük harfli ad => bilgi). Küçültme PHP'de: Türkçe collation'da SQL LOWER 'I'yı 'ı' yapar.
     *
     * @return array<string,array{name:string,type:string,maxLength:?int,nullable:bool}>
     */
    private function columnInfo(PDO $pdo, string $table): array
    {
        $stmt = $pdo->prepare(
            "SELECT COLUMN_NAME AS c, DATA_TYPE AS t, CHARACTER_MAXIMUM_LENGTH AS l, IS_NULLABLE AS n
             FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = 'dbo' AND TABLE_NAME = :t"
        );
        $stmt->execute([':t' => $table]);
        $columns = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $name = (string) $row['c'];
            $length = $row['l'] === null ? null : (int) $row['l'];
            $columns[$this->lower($name)] = [
                'name' => $name,
                'type' => $this->lower((string) $row['t']),
                'maxLength' => $length !== null && $length > 0 ? $length : null,
                'nullable' => strtoupper((string) $row['n']) === 'YES',
            ];
        }
        if ($columns === []) {
            throw new HttpException('Sitenin genel tablosu bulunamadı (' . $table . ').', 'NOT_SUPPORTED', 422);
        }

        return $columns;
    }

    /**
     * Anasayfa popup seçenekleri (eski panel ModalKey listesi): Kapalı, villa tipleri (tip_{id}), Last Minute,
     * özel liste sayfaları (CustomList_{sayfa id}). Eski panelde siteye özel vitrin/favori sayfaları vardı; kayıtlı değer
     * listede yoksa frontend onu "Mevcut değer" olarak gösterir.
     *
     * @return array<int,array{value:string,label:string,group:string}>
     */
    private function modalOptions(PDO $pdo): array
    {
        $options = [['value' => '', 'label' => 'Kapalı', 'group' => '']];

        try {
            $rows = $pdo->query('SELECT id, baslik FROM dbo.tip ORDER BY baslik ASC')->fetchAll(PDO::FETCH_ASSOC);
            foreach ($rows as $row) {
                $options[] = ['value' => 'tip_' . (int) $row['id'], 'label' => trim((string) $row['baslik']), 'group' => 'Villa Tipleri'];
            }
        } catch (\PDOException $e) {
            // tip tablosu olmayan kurulum
        }

        $options[] = ['value' => 'LastMinute', 'label' => 'Last Minute', 'group' => 'Sayfalar'];

        try {
            $stmt = $pdo->prepare('SELECT id, baslik FROM dbo.[' . $this->pageTableName($pdo) . '] WHERE cat = :cat ORDER BY baslik ASC');
            $stmt->execute([':cat' => $this->customListCategory()]);
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $options[] = ['value' => 'CustomList_' . (int) $row['id'], 'label' => trim((string) $row['baslik']), 'group' => 'Sayfalar'];
            }
        } catch (\PDOException $e) {
            // sayfalar tablosu olmayan kurulum
        }

        return $options;
    }

    private function pageTableName(PDO $pdo): string
    {
        return 'sayfalar' . $this->siteSuffix($pdo);
    }

    // CustomListsController ile aynı ayar: custom_list_page_categories[site] ya da custom_list_page_category (391).
    private function customListCategory(): int
    {
        $bySite = $this->app['custom_list_page_categories'] ?? [];
        $siteId = $this->siteId();
        if (is_array($bySite) && isset($bySite[$siteId])) {
            return (int) $bySite[$siteId];
        }

        return (int) ($this->app['custom_list_page_category'] ?? 391);
    }

    /** @param array<string,mixed> $columns */
    private function orderSql(array $columns): string
    {
        return isset($columns['id']) ? ' ORDER BY id' : '';
    }

    /** @param mixed $raw */
    private function toBool($raw): bool
    {
        if (is_bool($raw)) {
            return $raw;
        }
        $value = strtolower(trim((string) $raw));

        return $value === '1' || $value === 'true';
    }

    private function lower(string $value): string
    {
        return strtr($value, 'ABCDEFGHIJKLMNOPQRSTUVWXYZ', 'abcdefghijklmnopqrstuvwxyz');
    }
}
