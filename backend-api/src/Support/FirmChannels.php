<?php

declare(strict_types=1);

namespace App\Support;

use App\Core\HttpException;
use PDO;

/*
 * Başka firmaların satış kanalları (satis_kanallari.disFirma = 1).
 *
 * Kendi villamızı başka firma sattığında rezervasyon panele o firmanın kanalıyla girilir. Satış bizim olmadığı için
 * kazanç, indirim, ön ödeme ve ev sahibi hesabı yapılmaz: kayıtta sadece toplam tutar durur (saleBody), geri kalanı 0
 * yazılır; tutarAktar trigger'ı da kayitlar_odeme'ye 0 hesaplar.
 *
 * KtEstablishmentId: firmanın Kiralama Takvimi'ndeki id'si. "Rez. Oluştur" ile gelen rezervasyonda satan firma
 * KT'den okunur ve kanal bununla (yoksa aynı başlıkla) bulunur, yoksa eklenir.
 *
 * Kolonlar setup-collums.sql ile gelir; yoksa özellik kapalıdır, her şey eskisi gibi çalışır.
 */
final class FirmChannels
{
    use LegacySql;

    private const KT_TIMEOUT = 15;

    /** Komisyon oranı 0 iken tutarAktar'ın kazanç saydığı kayitlar kolonları. */
    public const PROFIT_COLUMNS = ['kar' => 'Kazanç', 'evsahibi_hakedis' => 'Firma hakedişi'];

    /** @var PDO */
    private $pdo;

    /** @var array<string,mixed> */
    private $app;

    public function __construct(PDO $pdo, array $app)
    {
        $this->pdo = $pdo;
        $this->app = $app;
    }

    public function supported(): bool
    {
        return SchemaColumns::exists($this->pdo, 'dbo.satis_kanallari', 'disFirma')
            && SchemaColumns::exists($this->pdo, 'dbo.satis_kanallari', 'KtEstablishmentId');
    }

    public function isExternal(int $channelId): bool
    {
        if ($channelId <= 0 || !$this->supported()) {
            return false;
        }
        $stmt = $this->pdo->prepare('SELECT COUNT(*) FROM dbo.satis_kanallari WHERE id = :id AND disFirma = 1');
        $this->execute($stmt, ['id' => $channelId]);

        return (int) $stmt->fetchColumn() > 0;
    }

    /** Kullanıcı bu kanalda "Başka firma" seçimini kapatmış (NULL: hiç seçilmemiş). */
    private function isOwn(int $channelId): bool
    {
        $stmt = $this->pdo->prepare('SELECT COUNT(*) FROM dbo.satis_kanallari WHERE id = :id AND disFirma = 0');
        $this->execute($stmt, ['id' => $channelId]);

        return (int) $stmt->fetchColumn() > 0;
    }

    /** Sorgudaki rezervasyon (kayitlar alias'ı) başka firmanın satışı mı: SQL koşulu; özellik kapalıysa hep yanlış. */
    public function externalSql(string $alias = 'k'): string
    {
        return $this->supported()
            ? "EXISTS (SELECT 1 FROM dbo.satis_kanallari dfk WHERE dfk.id = {$alias}.satis_kanallari_id AND dfk.disFirma = 1)"
            : '1 = 0';
    }

    /**
     * Başka firmanın satışında kaydedilecek tutarlar: sadece toplam; indirim, kazanç, ön ödeme ve kalan 0.
     *
     * @param array<string,mixed> $body reservation-update gövdesi
     * @param int|float|null $savedTotal gövdede toplam yoksa rezervasyonun kayıtlı toplamı
     * @return array<string,mixed>
     */
    public static function saleBody(array $body, $savedTotal): array
    {
        $total = array_key_exists('toplamTutar', $body) ? $body['toplamTutar'] : $savedTotal;
        if ($total !== null) {
            $body['listeFiyati'] = $total;
        }

        return array_replace($body, [
            'tur' => 1, // 2 (tamamı) olsaydı trigger ön ödemeyi toplam sayardı
            'onOdeme' => 0,
            'kalan' => 0,
            'onOdemeOrani' => 0,
            'kazancOrani' => 0,
            'indirimiKarsilayan' => 'site',
            'indirimSite' => 0,
        ]);
    }

    /**
     * KT rezervasyonunu satan firma. Sadece yöneticisi olduğumuz takvimlerde ve satış bizim değilse döner; yoksa null.
     * name null ise satan, KT'de kayıtlı olmayan bir WhatsApp numarasıdır (phone).
     *
     * @return array{id:int,name:?string,phone:?string}|null
     */
    public function ktFirm(int $ktReservationId, string $checkIn): ?array
    {
        $kt = new KtApi($this->pdo, $this->app);
        $response = $kt->request('GET', 'reservation/firmsales', [
            'startDate' => $checkIn,
            'endDate' => $checkIn,
            'dateType' => 'CheckIn',
        ], null, self::KT_TIMEOUT);

        $ownId = (int) $kt->establishmentId();
        $data = $this->value($response, 'Data');
        foreach (is_array($data) ? $data : [] as $row) {
            $row = (array) $row;
            if ((int) $this->value($row, 'ReservationId') !== $ktReservationId) {
                continue;
            }
            if ($ownId <= 0 || (int) $this->value($row, 'EstateAdministratorId') !== $ownId) {
                return null;
            }
            $id = (int) $this->value($row, 'EstablishmentId');
            $name = trim((string) preg_replace('/\s+/u', ' ', (string) $this->value($row, 'EstablishmentName')));
            if ($name === 'Whatsapp') {
                return ['id' => 0, 'name' => null, 'phone' => trim((string) $this->value($row, 'CustomerFullName')) ?: null];
            }
            if ($id <= 0 || $name === '' || $id === $ownId || (int) $this->value($row, 'SecondEstablishmentId') === $ownId) {
                return null;
            }

            return ['id' => $id, 'name' => mb_substr($name, 0, 200, 'UTF-8'), 'phone' => null];
        }

        return null;
    }

    /**
     * Firmanın kanalı: önce KT id'si, sonra aynı başlık (başka bir KT firmasına bağlı değilse).
     *
     * @param array{id:int,name:?string,phone:?string} $firm
     */
    public function find(array $firm, bool $lock = false): ?int
    {
        if ($firm['name'] === null || !$this->supported()) {
            return null;
        }
        $rows = $this->pdo->query('SELECT id, baslik, KtEstablishmentId FROM dbo.satis_kanallari'
            . ($lock ? ' WITH (UPDLOCK, HOLDLOCK)' : '') . ' ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
        $title = mb_strtolower($firm['name'], 'UTF-8');
        $byTitle = null;
        foreach ($rows as $row) {
            $linked = (int) $row['KtEstablishmentId'];
            if ($linked === $firm['id']) {
                return (int) $row['id'];
            }
            if ($byTitle === null && $linked <= 0 && mb_strtolower(trim((string) $row['baslik']), 'UTF-8') === $title) {
                $byTitle = (int) $row['id'];
            }
        }

        return $byTitle;
    }

    /**
     * Firmanın kanalını bulur, yoksa ekler. Aynı başlıklı elle açılmış kanal firmaya bağlanır; kullanıcının
     * "başka firma" seçimi (0 / 1) varsa ona dokunulmaz.
     *
     * @param array{id:int,name:?string,phone:?string} $firm
     */
    public function ensure(array $firm): int
    {
        if ($firm['name'] === null || !$this->supported()) {
            return 0;
        }
        $this->pdo->beginTransaction();
        try {
            $id = $this->find($firm, true);
            if ($id === null) {
                $id = $this->insertRow($this->pdo, 'satis_kanallari', [
                    'baslik' => $firm['name'], 'disFirma' => 1, 'KtEstablishmentId' => $firm['id'],
                ]);
            } else {
                $stmt = $this->pdo->prepare('UPDATE dbo.satis_kanallari SET KtEstablishmentId = :kt, disFirma = ISNULL(disFirma, 1)
                    WHERE id = :id AND (KtEstablishmentId IS NULL OR KtEstablishmentId <= 0 OR disFirma IS NULL)');
                $this->execute($stmt, ['kt' => $firm['id'], 'id' => $id]);
            }
            $this->pdo->commit();
        } catch (\Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }

        return $id;
    }

    /**
     * Yeni rezervasyon formu için satan firma. KT okunamazsa form açılır, kanal elle seçilir (okunamadi).
     *
     * @return array{ad:?string,telefon:?string,kanalId:?int,otomatik:bool,okunamadi:bool}|null
     */
    public function formInfo(int $ktReservationId, string $checkIn): ?array
    {
        try {
            $firm = $this->ktFirm($ktReservationId, $checkIn);
        } catch (HttpException $e) {
            return ['ad' => null, 'telefon' => null, 'kanalId' => null, 'otomatik' => false, 'okunamadi' => true];
        }
        if ($firm === null) {
            return null;
        }

        $channelId = $this->find($firm);

        return [
            'ad' => $firm['name'],
            'telefon' => $firm['phone'],
            'kanalId' => $channelId,
            // true: kanal kaydederken bulunur / eklenir ve başka firma sayılır (kullanıcı kanalda kapatmadıysa)
            'otomatik' => $firm['name'] !== null && $this->supported() && !($channelId !== null && $this->isOwn($channelId)),
            'okunamadi' => false,
        ];
    }

    /**
     * KT alan adları (büyük / küçük harf duyarsız).
     *
     * @param array<string,mixed> $row
     * @return mixed
     */
    private function value(array $row, string $key)
    {
        if (array_key_exists($key, $row)) {
            return $row[$key];
        }
        foreach ($row as $name => $value) {
            if (strcasecmp((string) $name, $key) === 0) {
                return $value;
            }
        }

        return null;
    }
}
