/* =====================================================================================
   eskifiyat < toplam_tutar olan rezervasyonlari duzelt (30.11.2026, villavillam #99207)
   SSMS'te ELLE calistirilir. Once tutarAktar guncellemesi icin Config > Setup Calistir yapilmis olmali (sart degil).
   -------------------------------------------------------------------------------------
   Sorun: eski panelde (scripts.asp rez_kayit) villa / tarih / fiyat degisince toplam_tutar yeniden yaziliyor ama
   eskifiyat hic yazilmiyordu. Indirimli gelen rezervasyonda eski liste fiyati kalinca eskifiyat < toplam_tutar oluyor;
   tutarAktar bunu EKSI indirim sayip firma indirimi olarak kardan dusuyordu -> kar sisik, ev sahibi hakedisi eksi
   (#99207: liste 34.260, toplam 40.112, kar 12.704, ev sahibi -5.482).

   Duzeltme: eskifiyat = toplam_tutar (indirim yok), ayrik indirim tutarlari (varsa) 0. kayitlar_odeme'yi tutarAktar
   yeniden hesaplar. on_odeme / kalan / toplam_tutar DEGISMEZ.

   Iki farkli sebep var, ayrilir:
     sebep = 'panel'    : kullanici_log_kaydi'nda bu rezervasyonun toplam_tutar / tarih degisikligi var -> duzeltilir
     sebep = 'belirsiz' : log yok. Bunlar bugunku API hatasi da olabilir (eskifiyat'a sadece indirim tutari yazilmis;
                          o durum villavillam-indirim-bolusumu-duzelt.sql ile toplam + eskifiyat olarak duzeltilir).
                          Varsayilan olarak YAZILMAZ; listeye bakip @belirsizleriDeDuzelt = 1 ile dahil edilebilir.

   KULLANIM
     1) @uygula = 0: hicbir sey yazmaz. Once @sadeceKayitId = 99207 ile dene, sonra NULL ile hepsine bak.
     2) Yedek:  SELECT * INTO dbo.kayitlar_yedek_20261130b FROM dbo.kayitlar;
                SELECT * INTO dbo.kayitlar_odeme_yedek_20261130b FROM dbo.kayitlar_odeme;
     3) @uygula = 1. Tek transaction; hata olursa geri alinir. Trigger "top 1 from inserted" ile calistigi icin
        kayitlar TEK TEK guncellenir.
   ===================================================================================== */
SET NOCOUNT ON;
SET XACT_ABORT ON;

DECLARE @uygula bit = 0;                 -- 0: sadece onizleme, 1: yaz
DECLARE @sadeceKayitId int = NULL;       -- orn. 99207; NULL: hepsi
DECLARE @belirsizleriDeDuzelt bit = 0;   -- 1: logu olmayanlari da eskifiyat = toplam yap
DECLARE @tolerans money = 2;             -- yuvarlama payi

IF OBJECT_ID(N'tempdb..#bozuk') IS NOT NULL DROP TABLE #bozuk;
CREATE TABLE #bozuk (
    id int NOT NULL PRIMARY KEY,
    site int NULL,
    evid int NULL,
    isNewSite bit NULL,
    eskiHam nvarchar(100) COLLATE DATABASE_DEFAULT NULL,
    toplamHam nvarchar(100) COLLATE DATABASE_DEFAULT NULL,
    eski money NULL,
    toplam money NULL,
    kod nvarchar(100) COLLATE DATABASE_DEFAULT NULL,
    logSayisi int NOT NULL DEFAULT 0,
    sonDegisiklik nvarchar(max) COLLATE DATABASE_DEFAULT NULL,
    sebep varchar(10) NULL
);

DECLARE @sql nvarchar(max) = N'
INSERT INTO #bozuk (id, site, evid, isNewSite, eskiHam, toplamHam, eski, toplam, kod)
SELECT k.id, k.site, k.evid, ' + CASE WHEN COL_LENGTH(N'[dbo].[kayitlar]', N'isNewSite') IS NULL THEN N'NULL' ELSE N'k.isNewSite' END + N',
       CONVERT(nvarchar(100), k.eskifiyat), CONVERT(nvarchar(100), k.toplam_tutar),
       TRY_CONVERT(money, REPLACE(dbo.fnTemizle(CONVERT(nvarchar(100), k.eskifiyat)), '','', ''.'')),
       TRY_CONVERT(money, REPLACE(dbo.fnTemizle(CONVERT(nvarchar(100), k.toplam_tutar)), '','', ''.'')),
       ' + CASE WHEN COL_LENGTH(N'[dbo].[kayitlar]', N'promotionCode') IS NULL THEN N'NULL' ELSE N'NULLIF(LTRIM(RTRIM(ISNULL(k.promotionCode, ''''))), '''')' END + N'
FROM dbo.kayitlar k
WHERE NULLIF(LTRIM(RTRIM(CONVERT(nvarchar(100), ISNULL(k.eskifiyat, '''')))), '''') IS NOT NULL
  AND (@sadeceKayitId IS NULL OR k.id = @sadeceKayitId);';
EXEC sp_executesql @sql, N'@sadeceKayitId int', @sadeceKayitId = @sadeceKayitId;

DELETE FROM #bozuk WHERE eski IS NULL OR toplam IS NULL OR eski <= 0 OR toplam <= 0 OR eski >= toplam - @tolerans;

-- Panel / yeni panel duzenleme izi (LogSave: degisiklikler ";/toplam_tutar=eski=yeni")
IF OBJECT_ID(N'[dbo].[kullanici_log_kaydi]', N'U') IS NOT NULL
BEGIN
    UPDATE b SET logSayisi = l.adet, sonDegisiklik = l.son
    FROM #bozuk b
    CROSS APPLY (SELECT COUNT(*) AS adet,
                        (SELECT TOP 1 CONVERT(nvarchar(max), x.degisiklikler) FROM dbo.kullanici_log_kaydi x
                          WHERE x.islm = N'rezervasyon' AND CONVERT(nvarchar(50), x.islm_id) = CONVERT(nvarchar(50), b.id)
                            AND (x.degisiklikler LIKE N'%toplam_tutar=%' OR x.degisiklikler LIKE N'%rez_tarihi=%' OR x.degisiklikler LIKE N'%gelecek_tarih=%')
                          ORDER BY x.id DESC) AS son
                 FROM dbo.kullanici_log_kaydi g
                 WHERE g.islm = N'rezervasyon' AND CONVERT(nvarchar(50), g.islm_id) = CONVERT(nvarchar(50), b.id)
                   AND (g.degisiklikler LIKE N'%toplam_tutar=%' OR g.degisiklikler LIKE N'%rez_tarihi=%' OR g.degisiklikler LIKE N'%gelecek_tarih=%')) l;
END;
UPDATE #bozuk SET sebep = CASE WHEN logSayisi > 0 THEN 'panel' ELSE 'belirsiz' END;

-- ONIZLEME: kar / ev sahibi simdi ve duzeltme sonrasi (trigger formulu: kar = liste x KO% - firma indirimi; indirim 0)
SELECT b.id, b.site, b.evid, b.sebep, b.isNewSite, b.kod,
       b.eskiHam AS eskifiyat_simdi, b.toplamHam AS toplam_tutar, b.toplam - b.eski AS eksi_indirim,
       ko.satis_bedeli AS odeme_satis_simdi, ko.indirim_site AS indirim_site_simdi,
       ko.kazanc_tutari AS kar_simdi, ko.evsahibi_kazanc_tutari AS evsahibi_simdi, ko.evsahibi_kalan AS mahsup_simdi,
       CASE WHEN k.kazancorani > 0 THEN b.toplam / 100 * TRY_CONVERT(float, k.kazancorani) END AS kar_yeni,
       CASE WHEN k.kazancorani > 0 THEN b.toplam - b.toplam / 100 * TRY_CONVERT(float, k.kazancorani) END AS evsahibi_yeni,
       b.sonDegisiklik
FROM #bozuk b
JOIN dbo.kayitlar k ON k.id = b.id
LEFT JOIN dbo.kayitlar_odeme ko ON ko.kayitid = b.id
ORDER BY b.sebep DESC, b.id DESC;

SELECT sebep, COUNT(*) AS kayit FROM #bozuk GROUP BY sebep;

IF @uygula = 1
BEGIN
    DECLARE @splitVar bit = CASE WHEN COL_LENGTH(N'[dbo].[kayitlar]', N'sitesahibi_indirimi') IS NOT NULL
                                  AND COL_LENGTH(N'[dbo].[kayitlar]', N'evsahibi_indirimi') IS NOT NULL THEN 1 ELSE 0 END;
    BEGIN TRANSACTION;
    DECLARE @id int, @yaz int = 0;
    DECLARE c CURSOR LOCAL FAST_FORWARD FOR
        SELECT id FROM #bozuk WHERE sebep = 'panel' OR @belirsizleriDeDuzelt = 1;
    OPEN c;
    FETCH NEXT FROM c INTO @id;
    WHILE @@FETCH_STATUS = 0
    BEGIN
        IF @splitVar = 1
            EXEC sp_executesql N'UPDATE dbo.kayitlar SET eskifiyat = toplam_tutar, sitesahibi_indirimi = 0, evsahibi_indirimi = 0 WHERE id = @id',
                 N'@id int', @id = @id;
        ELSE
            UPDATE dbo.kayitlar SET eskifiyat = toplam_tutar WHERE id = @id;
        SET @yaz += 1;
        FETCH NEXT FROM c INTO @id;
    END;
    CLOSE c;
    DEALLOCATE c;
    COMMIT TRANSACTION;
    PRINT N'Yazildi: ' + CONVERT(nvarchar(20), @yaz) + N' kayit. kayitlar_odeme tutarAktar ile yeniden hesaplandi.';
END
ELSE
    PRINT N'Onizleme (@uygula = 0): hicbir sey yazilmadi.';
