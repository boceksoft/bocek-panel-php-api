<?php

declare(strict_types=1);

namespace App\Controller;

use App\Core\HttpException;
use PDO;

/*
 * Rezervasyon operasyonları (Natsisa sağ sütun: Operasyon & Görevli, Rezervasyon Notları). Her işlem anında yazılır.
 *
 *   POST /backend-api/reservation-operations/arandi       -> kayitlar.arandi (panel aktif_pasif.asp cat=rezarama)
 *   POST /backend-api/reservation-operations/assignee     -> kayitlar.gorevliKullaniciId / gorevliKullaniciAdi (Natsisa kullanıcısı)
 *   POST /backend-api/reservation-operations/oznot        -> kayitlar.OzNot (panelin tek notu)
 *   POST /backend-api/reservation-operations/note-add     -> Reservation.ReservationNotes ekle
 *   POST /backend-api/reservation-operations/note-update  -> Reservation.ReservationNotes düzenle
 *   POST /backend-api/reservation-operations/note-delete  -> Reservation.ReservationNotes yumuşak sil (IsDeleted = 1)
 *   POST /backend-api/reservation-operations/ip-block     -> dbo.blockList (müşterinin talep IP'si, kayitlar.ip; panel ajax.asp islm=blockList)
 *   POST /backend-api/reservation-operations/onay-tarihi  -> kayitlar.onaylanmaTarihi (+ onaylanmaTarihi2 varsa); panel siparis_detaylari onaytarihi
 *
 * Kurulum: kolonlar setup/collums, not tablosu setup/reservation-notes. Eksikse 409 SETUP_REQUIRED.
 * Her işlem kullanici_log_kaydi'na yazılır (degisiklikler JSON: islem, alanlar[{alan, eski, yeni}]); not metni log'da
 * en fazla 1000 karakter. Not sorguları hem NoteId hem ReservationId ile süzülür (başka rezervasyonun notu değişmez).
 *
 * Ortak gövde: id (kayitlar.id), kullanici_id, kullanici_adi, natsisa_kullanici_id, islem_kodu (Natsisa ekler).
 */
final class ReservationOperationsController extends Controller
{
    private const NOTES_TABLE = 'Reservation.ReservationNotes';
    private const LOG_TEXT_LIMIT = 1000;
    /** blockList.minute üst sınırı: 10 yıl (dakika). */
    private const IP_BLOCK_MAX_MINUTES = 5256000;

    /** @var bool|null */
    private $hasLogDetailsColumn = null;

    /**
     * Arandı / aranmadı.
     *
     * @Post("arandi")
     * @body id int required Rezervasyon kimliği
     * @body arandi bool required true: arandı, false: aranmadı
     */
    public function called(): void
    {
        $pdo = $this->db->pdo();
        $id = $this->reservationId($pdo);
        $this->requireKayitlarColumns($pdo, ['arandi']);
        $value = filter_var($this->request->input('arandi', false), FILTER_VALIDATE_BOOLEAN);

        $old = $this->fetchOne($pdo, 'SELECT ISNULL(arandi, 0) AS arandi FROM kayitlar WHERE id = :id', [':id' => $id]);
        $before = $old && (bool) $old['arandi'];
        if ($before === $value) {
            $this->response->success(['id' => $id, 'arandi' => $value, 'degisti' => false]);
            return;
        }

        $this->transaction($pdo, function () use ($pdo, $id, $value, $before) {
            $this->execute($pdo->prepare('UPDATE kayitlar SET arandi = :v WHERE id = :id'), [':v' => $value ? 1 : 0, ':id' => $id]);
            $this->log(
                $pdo,
                $id,
                $value ? 'Rezervasyonu arandı olarak işaretledi.' : 'Rezervasyonu aranmadı olarak işaretledi.',
                'arandi',
                [['alan' => 'Arandı', 'eski' => $before ? 'Arandı' : 'Aranmadı', 'yeni' => $value ? 'Arandı' : 'Aranmadı']]
            );
        });

        $this->response->success(['id' => $id, 'arandi' => $value, 'degisti' => true]);
    }

    /**
     * Görevli (Natsisa kullanıcısı). Adı Natsisa workspace kullanıcısından gelir.
     *
     * @Post("assignee")
     * @body id int required Rezervasyon kimliği
     * @body kullaniciId int Natsisa kullanıcı id (boş/0: görevli kaldırılır)
     * @body kullaniciAdi string Natsisa kullanıcı adı (en fazla 100)
     */
    public function assignee(): void
    {
        $pdo = $this->db->pdo();
        $id = $this->reservationId($pdo);
        $this->requireKayitlarColumns($pdo, ['gorevliKullaniciId', 'gorevliKullaniciAdi']);

        $userId = (int) $this->request->input('kullaniciId', 0);
        $name = $this->line((string) $this->request->input('kullaniciAdi', ''));
        if ($userId > 0 && $name === '') {
            throw new HttpException('Görevlinin adı boş olamaz.', 'VALIDATION', 422);
        }
        if (mb_strlen($name) > 100) {
            throw new HttpException('Görevli adı en fazla 100 karakter olabilir.', 'VALIDATION', 422);
        }
        $newId = $userId > 0 ? $userId : null;
        $newName = $userId > 0 ? $name : null;

        $old = $this->fetchOne(
            $pdo,
            'SELECT gorevliKullaniciId, gorevliKullaniciAdi FROM kayitlar WHERE id = :id',
            [':id' => $id]
        ) ?: [];
        $oldId = $old['gorevliKullaniciId'] ?? null;
        $oldName = trim((string) ($old['gorevliKullaniciAdi'] ?? ''));
        if ((int) $oldId === (int) $newId && $oldName === (string) $newName) {
            $this->response->success(['id' => $id, 'gorevliKullaniciId' => $newId, 'gorevliKullaniciAdi' => $newName, 'degisti' => false]);
            return;
        }

        $this->transaction($pdo, function () use ($pdo, $id, $newId, $newName, $oldName) {
            $this->execute(
                $pdo->prepare('UPDATE kayitlar SET gorevliKullaniciId = :uid, gorevliKullaniciAdi = :name WHERE id = :id'),
                [':uid' => $newId, ':name' => $newName, ':id' => $id]
            );
            $this->log(
                $pdo,
                $id,
                $newName !== null ? 'Görevli atadı: ' . $newName : 'Görevliyi kaldırdı.',
                'gorevli',
                [['alan' => 'Görevli', 'eski' => $oldName, 'yeni' => (string) $newName]]
            );
        });

        $this->response->success(['id' => $id, 'gorevliKullaniciId' => $newId, 'gorevliKullaniciAdi' => $newName, 'degisti' => true]);
    }

    /**
     * Panelin tek notu (kayitlar.OzNot). Boş gönderilirse temizlenir.
     *
     * @Post("oznot")
     * @body id int required Rezervasyon kimliği
     * @body not string Not metni
     */
    public function panelNote(): void
    {
        $pdo = $this->db->pdo();
        $id = $this->reservationId($pdo);
        $columns = $this->requireKayitlarColumns($pdo, ['OzNot']);
        $text = $this->noteText((string) $this->request->input('not', ''));
        $column = $columns['oznot'];

        $old = $this->fetchOne($pdo, 'SELECT [' . $column . '] AS n FROM kayitlar WHERE id = :id', [':id' => $id]) ?: [];
        $before = trim((string) ($old['n'] ?? ''));
        if ($before === $text) {
            $this->response->success(['id' => $id, 'ozNot' => $text, 'degisti' => false]);
            return;
        }

        $this->transaction($pdo, function () use ($pdo, $id, $column, $text, $before) {
            $this->execute(
                $pdo->prepare('UPDATE kayitlar SET [' . $column . '] = :n WHERE id = :id'),
                [':n' => $text === '' ? null : $text, ':id' => $id]
            );
            $this->log(
                $pdo,
                $id,
                $text === '' ? 'Panel notunu temizledi.' : 'Panel notunu düzenledi.',
                'panel-notu',
                [['alan' => 'Panel notu', 'eski' => $this->clip($before), 'yeni' => $this->clip($text)]]
            );
        });

        $this->response->success(['id' => $id, 'ozNot' => $text, 'degisti' => true]);
    }

    /**
     * Rezervasyon notu ekler.
     *
     * @Post("note-add")
     * @body id int required Rezervasyon kimliği
     * @body not string required Not metni
     */
    public function addNote(): void
    {
        $pdo = $this->db->pdo();
        $id = $this->reservationId($pdo);
        $this->requireNotesTable($pdo);
        $text = $this->requiredNote();
        $userId = $this->natsisaUserId();
        $userName = $this->userName();

        $noteId = 0;
        $this->transaction($pdo, function () use ($pdo, $id, $text, $userId, $userName, &$noteId) {
            $stmt = $pdo->prepare(
                'INSERT INTO ' . self::NOTES_TABLE . ' (ReservationId, Note, CreatedByUserId, CreatedByName)
                 OUTPUT INSERTED.NoteId
                 VALUES (:id, :note, :uid, :name)'
            );
            $this->execute($stmt, [
                ':id' => $id,
                ':note' => $text,
                ':uid' => $userId > 0 ? $userId : null,
                ':name' => $userName !== '' ? $userName : null,
            ]);
            $noteId = (int) $stmt->fetchColumn();
            $this->log($pdo, $id, 'Rezervasyon notu ekledi.', 'not-ekle', [['alan' => 'Not', 'eski' => '', 'yeni' => $this->clip($text)]]);
        });

        $this->response->success(['id' => $id, 'not' => $this->noteRow($pdo, $id, $noteId)]);
    }

    /**
     * Rezervasyon notunu düzenler (herkes düzenleyebilir; son düzenleyen yazılır).
     *
     * @Post("note-update")
     * @body id int required Rezervasyon kimliği
     * @body notId int required Not (ReservationNotes.NoteId)
     * @body not string required Not metni
     */
    public function updateNote(): void
    {
        $pdo = $this->db->pdo();
        $id = $this->reservationId($pdo);
        $this->requireNotesTable($pdo);
        $noteId = $this->noteId();
        $text = $this->requiredNote();
        $old = $this->existingNote($pdo, $id, $noteId);
        $before = (string) $old['Note'];
        if (trim($before) === $text) {
            $this->response->success(['id' => $id, 'not' => $this->noteRow($pdo, $id, $noteId), 'degisti' => false]);
            return;
        }
        $userId = $this->natsisaUserId();
        $userName = $this->userName();

        $this->transaction($pdo, function () use ($pdo, $id, $noteId, $text, $before, $userId, $userName) {
            $this->execute(
                $pdo->prepare(
                    'UPDATE ' . self::NOTES_TABLE . '
                     SET Note = :note, UpdatedByUserId = :uid, UpdatedByName = :name, UpdatedAt = GETDATE()
                     WHERE NoteId = :nid AND ReservationId = :id AND ISNULL(IsDeleted, 0) = 0'
                ),
                [
                    ':note' => $text,
                    ':uid' => $userId > 0 ? $userId : null,
                    ':name' => $userName !== '' ? $userName : null,
                    ':nid' => $noteId,
                    ':id' => $id,
                ]
            );
            $this->log(
                $pdo,
                $id,
                'Rezervasyon notunu düzenledi.',
                'not-duzenle',
                [['alan' => 'Not', 'eski' => $this->clip($before), 'yeni' => $this->clip($text)]]
            );
        });

        $this->response->success(['id' => $id, 'not' => $this->noteRow($pdo, $id, $noteId), 'degisti' => true]);
    }

    /**
     * Rezervasyon notunu siler (yumuşak: IsDeleted = 1, satır kalır).
     *
     * @Post("note-delete")
     * @body id int required Rezervasyon kimliği
     * @body notId int required Not (ReservationNotes.NoteId)
     */
    public function deleteNote(): void
    {
        $pdo = $this->db->pdo();
        $id = $this->reservationId($pdo);
        $this->requireNotesTable($pdo);
        $noteId = $this->noteId();
        $old = $this->existingNote($pdo, $id, $noteId);
        $userId = $this->natsisaUserId();
        $userName = $this->userName();

        $this->transaction($pdo, function () use ($pdo, $id, $noteId, $old, $userId, $userName) {
            $this->execute(
                $pdo->prepare(
                    'UPDATE ' . self::NOTES_TABLE . '
                     SET IsDeleted = 1, UpdatedByUserId = :uid, UpdatedByName = :name, UpdatedAt = GETDATE()
                     WHERE NoteId = :nid AND ReservationId = :id AND ISNULL(IsDeleted, 0) = 0'
                ),
                [
                    ':uid' => $userId > 0 ? $userId : null,
                    ':name' => $userName !== '' ? $userName : null,
                    ':nid' => $noteId,
                    ':id' => $id,
                ]
            );
            $this->log(
                $pdo,
                $id,
                'Rezervasyon notunu sildi.',
                'not-sil',
                [['alan' => 'Not', 'eski' => $this->clip((string) $old['Note']), 'yeni' => '']]
            );
        });

        $this->response->success(['id' => $id, 'notId' => $noteId]);
    }

    /**
     * Müşterinin talep gönderdiği IP'yi (kayitlar.ip) engeller / engelini bitirir. Eski panelle aynı tablo ve mantık:
     * dbo.blockList (ip, minute, modifiedDate); engel bitişi = DATEADD(MINUTE, minute, modifiedDate). Sitenin ön yüzü
     * bu tabloya bakarak 403 döner (baglanti.asp). IP frontend'den alınmaz, rezervasyondan okunur.
     * Tablo sitede yoksa eski panel şemasıyla oluşturulur (var olan tabloya dokunulmaz). Kayıt silinmez:
     * dakika 0 engeli bitirir (minute = 0), panelin "Engeli Bitir"i ile aynı.
     *
     * @Post("ip-block")
     * @body id int required Rezervasyon kimliği
     * @body dakika int required Engel süresi (dakika). 0: engeli bitir
     */
    public function ipBlock(): void
    {
        $pdo = $this->db->pdo();
        $id = $this->reservationId($pdo);
        $minutes = (int) $this->request->input('dakika', -1);
        if ($minutes < 0 || $minutes > self::IP_BLOCK_MAX_MINUTES) {
            throw new HttpException('Geçerli bir engel süresi seçin.', 'VALIDATION', 422);
        }

        $row = $this->fetchOne($pdo, 'SELECT * FROM kayitlar WHERE id = :id', [':id' => $id]) ?: [];
        $ip = $this->reservationIpFromRow($row);
        if ($ip === '') {
            throw new HttpException('Bu rezervasyonda kayıtlı IP adresi yok.', 'VALIDATION', 422);
        }

        $this->ensureBlockListTable($pdo);
        $before = $this->ipBlockInfo($pdo, $ip);
        if ($minutes === 0 && !$before['engelli']) {
            $this->response->success(['id' => $id, 'ipEngel' => $before, 'degisti' => false]);
            return;
        }

        $this->transaction($pdo, function () use ($pdo, $id, $ip, $minutes, $before) {
            $exists = $this->fetchOne($pdo, 'SELECT TOP 1 1 AS x FROM blockList WHERE ip = :ip', [':ip' => $ip]);
            if ($exists) {
                $this->execute(
                    $pdo->prepare('UPDATE blockList SET [minute] = :m, modifiedDate = GETDATE() WHERE ip = :ip'),
                    [':m' => $minutes, ':ip' => $ip]
                );
            } else {
                $this->execute(
                    $pdo->prepare('INSERT INTO blockList (ip, [minute], modifiedDate) VALUES (:ip, :m, GETDATE())'),
                    [':ip' => $ip, ':m' => $minutes]
                );
            }

            $after = $this->ipBlockInfo($pdo, $ip);
            $old = $before['engelli'] ? 'Engelli (' . $before['bitis'] . ' bitiş)' : 'Engelsiz';
            $new = $minutes === 0 ? 'Engelsiz' : 'Engelli (' . $after['bitis'] . ' bitiş)';
            $this->log(
                $pdo,
                $id,
                $minutes === 0
                    ? $ip . ' IP adresinin engelini bitirdi.'
                    : $ip . ' IP adresini ' . $this->durationText($minutes) . ' engelledi.',
                'ip-engel',
                [['alan' => 'IP engeli (' . $ip . ')', 'eski' => $old, 'yeni' => $new]]
            );
        });

        $this->response->success(['id' => $id, 'ipEngel' => $this->ipBlockInfo($pdo, $ip), 'degisti' => true]);
    }

    /**
     * Onay tarihi elle düzeltme. Onay tarihi ilk onayda bir kez yazılır (açığa alıp yeniden onaylamak kaydırmaz);
     * yanlış ya da eksikse buradan düzeltilir. Potansiyel raporu onaylı kayıtları bu tarihe göre listeler.
     * Panel formatı: onaylanmaTarihi YYYY-MM-DD (varchar), onaylanmaTarihi2 (date) varsa aynı gün.
     *
     * @Post("onay-tarihi")
     * @body id int required Rezervasyon kimliği
     * @body onayTarihi string required YYYY-MM-DD (bugünden ileri olamaz)
     */
    public function approvalDate(): void
    {
        $pdo = $this->db->pdo();
        $id = $this->reservationId($pdo);
        $columns = $this->requireKayitlarColumns($pdo, ['onaylanmaTarihi']);
        $has2 = isset($columns['onaylanmatarihi2']);

        $raw = trim((string) $this->request->input('onayTarihi', ''));
        $date = \DateTime::createFromFormat('!Y-m-d', $raw);
        if ($date === false || $date->format('Y-m-d') !== $raw) {
            throw new HttpException('Geçerli bir onay tarihi seçin (YYYY-AA-GG).', 'VALIDATION', 422);
        }
        if ($raw > (new \DateTime('today'))->format('Y-m-d')) {
            throw new HttpException('Onay tarihi bugünden ileri olamaz.', 'VALIDATION', 422);
        }

        $old = $this->fetchOne(
            $pdo,
            "SELECT CONVERT(varchar(10), " . ($has2 ? 'ISNULL(onaylanmaTarihi2, ' : '(') . "
                CASE WHEN CHARINDEX('-', onaylanmaTarihi) > 0 THEN TRY_CONVERT(date, onaylanmaTarihi, 102)
                     ELSE TRY_CONVERT(date, onaylanmaTarihi, 103) END), 23) AS onay
             FROM kayitlar WHERE id = :id",
            [':id' => $id]
        ) ?: [];
        $before = trim((string) ($old['onay'] ?? ''));
        if ($before === $raw) {
            $this->response->success(['id' => $id, 'onayTarihi' => $raw, 'degisti' => false]);
            return;
        }

        $this->transaction($pdo, function () use ($pdo, $id, $raw, $before, $has2) {
            $this->execute(
                $pdo->prepare('UPDATE kayitlar SET onaylanmaTarihi = :v' . ($has2 ? ', onaylanmaTarihi2 = :v2' : '') . ' WHERE id = :id'),
                $has2 ? [':v' => $raw, ':v2' => $raw, ':id' => $id] : [':v' => $raw, ':id' => $id]
            );
            $fmt = function (string $ymd): string {
                return $ymd === '' ? '-' : substr($ymd, 8, 2) . '.' . substr($ymd, 5, 2) . '.' . substr($ymd, 0, 4);
            };
            $this->log(
                $pdo,
                $id,
                'Onay tarihini ' . $fmt($raw) . ' olarak değiştirdi.',
                'onay-tarihi',
                [['alan' => 'Onay tarihi', 'eski' => $fmt($before), 'yeni' => $fmt($raw)]]
            );
        });

        $this->response->success(['id' => $id, 'onayTarihi' => $raw, 'degisti' => true]);
    }

    /** blockList yoksa eski panel şemasıyla (setup-collums.sql ile aynı) oluşturur. Var olan tabloya dokunmaz. */
    private function ensureBlockListTable(PDO $pdo): void
    {
        $pdo->exec("
IF OBJECT_ID(N'[dbo].[blockList]', N'U') IS NULL
BEGIN
    CREATE TABLE [dbo].[blockList]
    (
        [id]           int IDENTITY(1,1) NOT NULL CONSTRAINT [PK_blockList] PRIMARY KEY,
        [ip]           nvarchar(200) NULL,
        [minute]       int NULL,
        [createdDate]  datetime NULL CONSTRAINT [DF_blockList_createdDate] DEFAULT GETDATE(),
        [modifiedDate] datetime NULL CONSTRAINT [DF_blockList_modifiedDate] DEFAULT GETDATE()
    );
END;");
    }

    /**
     * Rezervasyonun IP adresi: kayitlar.ip, bos ise kayitlar.ipAddress (ovillam vb. sitelerde IP bu kolonda).
     * Virgullu liste gelirse (proxy zinciri) ilk adres alinir.
     *
     * @param array<string,mixed> $row
     */
    private function reservationIpFromRow(array $row): string
    {
        $values = [];
        foreach ($row as $key => $value) {
            $values[strtolower((string) $key)] = $value;
        }
        foreach (['ip', 'ipaddress'] as $key) {
            $ip = trim(explode(',', (string) ($values[$key] ?? ''))[0]);
            if ($ip !== '') {
                return $ip;
            }
        }

        return '';
    }

    /**
     * IP'nin engel durumu (reservationdetail detay.ipEngel ile aynı biçim).
     *
     * @return array{ip:string,tabloVar:bool,engelli:bool,bitis:?string,dakika:int}
     */
    private function ipBlockInfo(PDO $pdo, string $ip): array
    {
        $row = $this->fetchOne(
            $pdo,
            "SELECT TOP 1 ISNULL([minute], 0) AS dakika,
                    CONVERT(varchar(19), DATEADD(MINUTE, ISNULL([minute], 0), modifiedDate), 120) AS bitis,
                    CASE WHEN DATEADD(MINUTE, ISNULL([minute], 0), modifiedDate) >= GETDATE() AND ISNULL([minute], 0) > 0
                         THEN 1 ELSE 0 END AS engelli
             FROM blockList WHERE ip = :ip
             ORDER BY DATEADD(MINUTE, ISNULL([minute], 0), modifiedDate) DESC",
            [':ip' => $ip]
        ) ?: [];
        $blocked = (int) ($row['engelli'] ?? 0) === 1;

        return [
            'ip' => $ip,
            'tabloVar' => true,
            'engelli' => $blocked,
            'bitis' => $blocked ? (string) $row['bitis'] : null,
            'dakika' => (int) ($row['dakika'] ?? 0),
        ];
    }

    private function durationText(int $minutes): string
    {
        $units = [[525600, 'yıl'], [43200, 'ay'], [10080, 'hafta'], [1440, 'gün'], [60, 'saat']];
        foreach ($units as [$size, $label]) {
            if ($minutes % $size === 0) {
                return ($minutes / $size) . ' ' . $label;
            }
        }

        return $minutes . ' dakika';
    }

    // ---------------------------------------------------------------- yardımcılar

    private function reservationId(PDO $pdo): int
    {
        $id = (int) $this->request->input('id', 0);
        if ($id <= 0) {
            throw new HttpException('Lütfen geçerli bir rezervasyon ID gönderin.', 'VALIDATION', 422);
        }
        if (!$this->fetchOne($pdo, 'SELECT TOP 1 1 AS x FROM kayitlar WHERE id = :id', [':id' => $id])) {
            throw new HttpException('Belirtilen ID ile rezervasyon bulunamadı.', 'NOT_FOUND', 404);
        }

        return $id;
    }

    /**
     * kayitlar'da gereken kolonlar; eksikse 409. Dönüş: küçük harf ad => gerçek ad.
     *
     * @param array<int,string> $required
     * @return array<string,string>
     */
    private function requireKayitlarColumns(PDO $pdo, array $required): array
    {
        $columns = $this->columns($pdo, 'dbo', 'kayitlar');
        $missing = array_values(array_filter($required, function (string $c) use ($columns): bool {
            return !isset($columns[strtolower($c)]);
        }));
        if ($missing !== []) {
            throw new HttpException(
                'Bu sitede kayitlar tablosunda eksik kolon var (' . implode(', ', $missing) . '). Önce POST /setup/collums çalıştırılmalı.',
                'SETUP_REQUIRED',
                409
            );
        }

        return $columns;
    }

    private function requireNotesTable(PDO $pdo): void
    {
        $columns = $this->columns($pdo, 'Reservation', 'ReservationNotes');
        foreach (['noteid', 'reservationid', 'note', 'createdbyuserid', 'createdbyname', 'createdat', 'updatedbyuserid', 'updatedbyname', 'updatedat', 'isdeleted'] as $column) {
            if (!isset($columns[$column])) {
                throw new HttpException(
                    'Rezervasyon notları tablosu bu sitede eksik kurulu. Önce POST /setup/reservation-notes çalıştırılmalı.',
                    'SETUP_REQUIRED',
                    409
                );
            }
        }
    }

    /**
     * @return array<string,mixed>
     */
    private function existingNote(PDO $pdo, int $id, int $noteId): array
    {
        $row = $this->fetchOne(
            $pdo,
            'SELECT NoteId, Note FROM ' . self::NOTES_TABLE . ' WHERE NoteId = :nid AND ReservationId = :id AND ISNULL(IsDeleted, 0) = 0',
            [':nid' => $noteId, ':id' => $id]
        );
        if (!$row) {
            throw new HttpException('Not bu rezervasyonda bulunamadı.', 'NOT_FOUND', 404);
        }

        return $row;
    }

    /**
     * Not satırı (reservationdetail detay.notlar.liste ile aynı biçim).
     *
     * @return array<string,mixed>|null
     */
    private function noteRow(PDO $pdo, int $id, int $noteId)
    {
        $row = $this->fetchOne(
            $pdo,
            'SELECT NoteId, Note, CreatedByName, CONVERT(varchar(19), CreatedAt, 120) AS CreatedAt,
                    UpdatedByName, CONVERT(varchar(19), UpdatedAt, 120) AS UpdatedAt
             FROM ' . self::NOTES_TABLE . ' WHERE NoteId = :nid AND ReservationId = :id',
            [':nid' => $noteId, ':id' => $id]
        );
        if (!$row) {
            return null;
        }

        return [
            'id' => (int) $row['NoteId'],
            'not' => (string) ($row['Note'] ?? ''),
            'olusturan' => trim((string) ($row['CreatedByName'] ?? '')),
            'olusturmaTarihi' => $row['CreatedAt'],
            'guncelleyen' => trim((string) ($row['UpdatedByName'] ?? '')),
            'guncellemeTarihi' => $row['UpdatedAt'],
        ];
    }

    private function noteId(): int
    {
        $noteId = (int) $this->request->input('notId', 0);
        if ($noteId <= 0) {
            throw new HttpException('Not seçilmedi.', 'VALIDATION', 422);
        }

        return $noteId;
    }

    private function requiredNote(): string
    {
        $text = $this->noteText((string) $this->request->input('not', ''));
        if ($text === '') {
            throw new HttpException('Not boş olamaz.', 'VALIDATION', 422);
        }

        return $text;
    }

    /** Not metni: satır sonları korunur, baş/son boşluk atılır, satır sonları \n'e çevrilir. */
    private function noteText(string $value): string
    {
        return trim(str_replace(["\r\n", "\r"], "\n", $value));
    }

    /** Tek satır metin. */
    private function line(string $value): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', $value));
    }

    /** Log için en fazla 1000 karakter. */
    private function clip(string $text): string
    {
        return mb_strlen($text) > self::LOG_TEXT_LIMIT ? mb_substr($text, 0, self::LOG_TEXT_LIMIT) . '…' : $text;
    }

    /**
     * Kolonlar: küçük harf ad => gerçek ad. Tablo yoksa boş.
     *
     * @return array<string,string>
     */
    private function columns(PDO $pdo, string $schema, string $table): array
    {
        $stmt = $pdo->prepare('SELECT COLUMN_NAME FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = :schema AND TABLE_NAME = :table');
        $this->execute($stmt, [':schema' => $schema, ':table' => $table]);
        $columns = [];
        foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $name) {
            $columns[strtolower((string) $name)] = (string) $name;
        }

        return $columns;
    }

    /**
     * @param array<string,mixed> $params
     * @return array<string,mixed>|false
     */
    private function fetchOne(PDO $pdo, string $sql, array $params = [])
    {
        $stmt = $pdo->prepare($sql);
        $this->execute($stmt, $params);

        return $stmt->fetch(PDO::FETCH_ASSOC);
    }

    /**
     * @param array<string,mixed> $params
     */
    private function execute(\PDOStatement $stmt, array $params): void
    {
        foreach ($params as $key => $value) {
            if ($value === null) {
                $stmt->bindValue($key, null, PDO::PARAM_NULL);
            } elseif (is_int($value)) {
                $stmt->bindValue($key, $value, PDO::PARAM_INT);
            } else {
                $stmt->bindValue($key, (string) $value, PDO::PARAM_STR);
            }
        }
        $stmt->execute();
    }

    private function transaction(PDO $pdo, callable $work): void
    {
        $pdo->beginTransaction();
        try {
            $work();
            $pdo->commit();
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    // ---------------------------------------------------------------- log (ReservationStatusController ile aynı biçim)

    /**
     * @param array<int,array{alan:string,eski:string,yeni:string}> $changes
     */
    private function log(PDO $pdo, int $id, string $message, string $action, array $changes): void
    {
        $userName = $this->userName();
        if ($userName !== '') {
            $message .= ' (' . $userName . ')';
        }
        $params = [
            ':islmId' => (string) $id,
            ':aciklama' => $message,
            ':kullaniciId' => (int) $this->request->input('kullanici_id', 0),
        ];
        $details = [
            'kaynak' => $this->natsisaUserId() > 0 || $userName !== '' ? 'natsisa' : 'api',
            'kullaniciAdi' => $userName,
            'natsisaKullaniciId' => $this->natsisaUserId(),
            'islem' => $action,
            'alanlar' => $changes,
        ];
        $actionCode = (string) $this->request->input('islem_kodu', '');
        if (preg_match('/^[A-Za-z0-9-]{1,64}$/', $actionCode) === 1) {
            $details['islemKodu'] = $actionCode;
        }

        if ($this->hasLogDetailsColumn($pdo)) {
            $json = json_encode($details, JSON_UNESCAPED_UNICODE);
            $stmt = $pdo->prepare(
                "INSERT INTO kullanici_log_kaydi (islm, islm_id, aciklama, kullanici_id, degisiklikler)
                 VALUES ('rezervasyon', :islmId, :aciklama, :kullaniciId, :degisiklikler)"
            );
            $params[':degisiklikler'] = $json === false ? null : $json;
        } else {
            $stmt = $pdo->prepare(
                "INSERT INTO kullanici_log_kaydi (islm, islm_id, aciklama, kullanici_id)
                 VALUES ('rezervasyon', :islmId, :aciklama, :kullaniciId)"
            );
        }
        $this->execute($stmt, $params);
    }

    private function userName(): string
    {
        $name = trim((string) preg_replace('/\s+/u', ' ', (string) $this->request->input('kullanici_adi', '')));

        return mb_substr($name, 0, 100);
    }

    private function natsisaUserId(): int
    {
        return max(0, (int) $this->request->input('natsisa_kullanici_id', 0));
    }

    private function hasLogDetailsColumn(PDO $pdo): bool
    {
        if ($this->hasLogDetailsColumn === null) {
            $stmt = $pdo->query("SELECT COL_LENGTH('dbo.kullanici_log_kaydi', 'degisiklikler') AS len");
            $row = $stmt ? $stmt->fetch(PDO::FETCH_ASSOC) : false;
            $this->hasLogDetailsColumn = is_array($row) && $row['len'] !== null;
        }

        return $this->hasLogDetailsColumn;
    }
}
