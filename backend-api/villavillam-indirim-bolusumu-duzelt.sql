/* =====================================================================================
   VILLAVILLAM — API rezervasyonlarinda indirim bolusumunu doldur (30.11.2026, #95597)
   SSMS'te ELLE calistirilir.
   -------------------------------------------------------------------------------------
   Sorun: villavillam-api SendReservation kayitlar'a sitesahibi_indirimi / evsahibi_indirimi yazmiyordu. tutarAktar
   trigger'i bu durumda indirimin TAMAMINI firmaya yaziyor; ev sahibi hakedisi fazla, site kazanci eksik cikiyordu
   (#95597: 6.420 / 40.280 yerine 8.540 / 38.160). Ayrica promosyonsuz donem indiriminde eskifiyat'a sadece indirim
   tutari yaziliyordu (eskifiyat < toplam_tutar).

   Kural (yeni API ile ayni):
     promosyon       : tamami firma (promotionCodes: tutar kodu -> value; yuzde kodu -> toplam x v / (100 - v))
     donem indirimi  : villanin indirim turu (indirimler.discountType) 1 Acenta -> firma, 2 Ev Sahibi -> ev sahibi,
                       3 / bos / bulunamadi -> Genel: komisyon% kadari firma, kalani ev sahibi
   on_odeme / kalan DEGISMEZ (tahsil edilmis para). Sadece bolusum (ve bozuk eskifiyat) yazilir; kayitlar_odeme'yi
   tutarAktar trigger'i yeniden hesaplar. Trigger "top 1 from inserted" ile calistigi icin kayitlar TEK TEK guncellenir.

   KULLANIM
     1) @uygula = 0: hicbir sey yazmaz; degisecek kayitlari ve yeni hakedisi gosterir. Once @sadeceKayitId = 95597 dene.
     2) Yedek:  SELECT * INTO dbo.kayitlar_yedek_20261130 FROM dbo.kayitlar;
                SELECT * INTO dbo.kayitlar_odeme_yedek_20261130 FROM dbo.kayitlar_odeme;
     3) @uygula = 1. Tek transaction; hata olursa geri alinir.
   ===================================================================================== */
SET NOCOUNT ON;
SET XACT_ABORT ON;

DECLARE @uygula bit = 0;              -- 0: sadece onizleme, 1: yaz
DECLARE @sadeceKayitId int = NULL;    -- orn. 95597; NULL: hepsi
DECLARE @site int = NULL;             -- kayitlar.site filtresi; NULL: hepsi
DECLARE @fiyatSite int = 1;           -- indirimler.site (API PRICE_SITE)

IF COL_LENGTH(N'[dbo].[kayitlar]', N'sitesahibi_indirimi') IS NULL OR COL_LENGTH(N'[dbo].[kayitlar]', N'evsahibi_indirimi') IS NULL
BEGIN
    RAISERROR(N'kayitlar.sitesahibi_indirimi / evsahibi_indirimi yok: once Config > Setup Calistir.', 16, 1);
    RETURN;
END;

IF OBJECT_ID(N'tempdb..#src') IS NOT NULL DROP TABLE #src;
CREATE TABLE #src (
    id int NOT NULL PRIMARY KEY,
    evid int NULL,
    rezTarihi date NULL,
    cikisTarihi date NULL,
    eskiHam nvarchar(100) COLLATE DATABASE_DEFAULT NULL,
    eski money NULL,
    toplam money NULL,
    onOdeme money NULL,
    komisyon float NULL,
    kod nvarchar(100) COLLATE DATABASE_DEFAULT NULL,
    eskiBozuk bit NOT NULL DEFAULT 0,
    eskiYeni money NULL,
    indirim money NULL,
    promosyon money NULL,
    donem money NULL,
    tur int NULL,
    firma money NULL,
    evsahibi money NULL
);

INSERT INTO #src (id, evid, rezTarihi, cikisTarihi, eskiHam, eski, toplam, onOdeme, komisyon, kod)
SELECT k.id, k.evid,
       TRY_CONVERT(date, k.rez_tarihi), TRY_CONVERT(date, k.gelecek_tarih),
       CONVERT(nvarchar(100), k.eskifiyat),
       TRY_CONVERT(money, REPLACE(dbo.fnTemizle(CONVERT(nvarchar(100), k.eskifiyat)), ',', '.')),
       TRY_CONVERT(money, REPLACE(dbo.fnTemizle(CONVERT(nvarchar(100), k.toplam_tutar)), ',', '.')),
       TRY_CONVERT(money, REPLACE(dbo.fnTemizle(CONVERT(nvarchar(100), k.on_odeme)), ',', '.')),
       ISNULL(TRY_CONVERT(float, REPLACE(CONVERT(nvarchar(50), k.kazancorani), ',', '.')), 0),
       NULLIF(LTRIM(RTRIM(ISNULL(k.promotionCode, ''))), '')
FROM dbo.kayitlar k
WHERE ISNULL(k.isNewSite, 0) = 1
  AND ISNULL(TRY_CONVERT(money, k.sitesahibi_indirimi), 0) + ISNULL(TRY_CONVERT(money, k.evsahibi_indirimi), 0) = 0
  AND NULLIF(LTRIM(RTRIM(CONVERT(nvarchar(100), ISNULL(k.eskifiyat, '')))), '') IS NOT NULL
  AND (@sadeceKayitId IS NULL OR k.id = @sadeceKayitId)
  AND (@site IS NULL OR k.site = @site);

DELETE FROM #src WHERE eski IS NULL OR toplam IS NULL OR toplam <= 0 OR eski <= 0;

-- Bozuk eskifiyat (promosyonsuz donem indirimi: eskifiyat = sadece indirim tutari) -> liste = toplam + eskifiyat
UPDATE #src SET eskiBozuk = 1, eskiYeni = toplam + eski, indirim = eski
WHERE eski < toplam AND kod IS NULL;
UPDATE #src SET eskiYeni = eski, indirim = eski - toplam WHERE eskiBozuk = 0;
DELETE FROM #src WHERE indirim IS NULL OR indirim <= 2;

-- Promosyon tutari (tamami firma)
UPDATE s SET promosyon =
    CASE WHEN p.code IS NULL THEN 0
         WHEN ISNULL(p.isPrice, 0) = 1 THEN TRY_CONVERT(money, p.value)
         WHEN TRY_CONVERT(float, p.value) > 0 AND TRY_CONVERT(float, p.value) < 100
              THEN ROUND(s.toplam * TRY_CONVERT(float, p.value) / (100 - TRY_CONVERT(float, p.value)), 0)
         ELSE 0 END
FROM #src s
OUTER APPLY (SELECT TOP 1 pc.code, pc.isPrice, pc.value FROM dbo.promotionCodes pc WHERE pc.code = s.kod) p;
UPDATE #src SET promosyon = CASE WHEN ISNULL(promosyon, 0) > indirim THEN indirim ELSE ISNULL(promosyon, 0) END;
UPDATE #src SET donem = indirim - promosyon;

-- Donem indiriminin turu (kolon yoksa Genel)
UPDATE #src SET tur = 3;
IF COL_LENGTH(N'[dbo].[indirimler]', N'discountType') IS NOT NULL
BEGIN
    EXEC sp_executesql N'
        UPDATE s SET tur = ISNULL(t.discountType, 3)
        FROM #src s
        OUTER APPLY (SELECT TOP 1 TRY_CONVERT(int, i.discountType) AS discountType
                     FROM dbo.indirimler i
                     WHERE i.site = @fiyatSite AND i.emlak = s.evid AND ISNULL(i.oran, 0) > 0
                       AND i.tarih1 < s.cikisTarihi AND i.tarih2 >= s.rezTarihi
                     ORDER BY i.tarih1) t
        WHERE s.donem > 0;', N'@fiyatSite int', @fiyatSite = @fiyatSite;
END;

UPDATE #src SET
    firma = promosyon + CASE WHEN tur = 1 THEN donem WHEN tur = 2 THEN 0 ELSE ROUND(donem * komisyon / 100, 0) END;
UPDATE #src SET evsahibi = indirim - firma;

-- ONIZLEME: mevcut kayitlar_odeme ile yeni hakedis (trigger formulu: kar = liste x KO% - firma indirimi)
SELECT s.id, s.evid, s.kod,
       s.eskiHam AS eskifiyat_simdi, s.eskiYeni AS liste_fiyati, s.toplam, s.onOdeme, s.komisyon,
       s.promosyon, s.donem, s.tur AS donem_turu, s.firma AS yeni_firma_indirimi, s.evsahibi AS yeni_evsahibi_indirimi,
       ko.kazanc_tutari AS kar_simdi, ko.evsahibi_kazanc_tutari AS evsahibi_simdi, ko.evsahibi_kalan AS mahsup_simdi,
       CASE WHEN s.komisyon > 0 THEN s.eskiYeni / 100 * s.komisyon - s.firma END AS kar_yeni,
       CASE WHEN s.komisyon > 0 THEN s.toplam - (s.eskiYeni / 100 * s.komisyon - s.firma) END AS evsahibi_yeni,
       CASE WHEN s.komisyon > 0 THEN s.onOdeme - (s.eskiYeni / 100 * s.komisyon - s.firma) END AS mahsup_yeni,
       s.eskiBozuk
FROM #src s
LEFT JOIN dbo.kayitlar_odeme ko ON ko.kayitid = s.id
ORDER BY s.id DESC;

SELECT COUNT(*) AS kayit, SUM(CASE WHEN eskiBozuk = 1 THEN 1 ELSE 0 END) AS eskifiyat_bozuk,
       SUM(CASE WHEN promosyon > 0 THEN 1 ELSE 0 END) AS promosyonlu
FROM #src;

IF @uygula = 1
BEGIN
    BEGIN TRANSACTION;
    DECLARE @id int, @firma money, @evsahibi money, @bozuk bit, @eskiYeni money, @eskiHam nvarchar(100), @onEk nvarchar(20);
    DECLARE c CURSOR LOCAL FAST_FORWARD FOR SELECT id, firma, evsahibi, eskiBozuk, eskiYeni, eskiHam FROM #src;
    OPEN c;
    FETCH NEXT FROM c INTO @id, @firma, @evsahibi, @bozuk, @eskiYeni, @eskiHam;
    WHILE @@FETCH_STATUS = 0
    BEGIN
        IF @bozuk = 1
        BEGIN
            -- Para birimi on eki korunur (API "₺2650" gibi yazar)
            SET @onEk = CASE WHEN PATINDEX(N'%[0-9]%', @eskiHam) > 1 THEN LEFT(@eskiHam, PATINDEX(N'%[0-9]%', @eskiHam) - 1) ELSE N'' END;
            UPDATE dbo.kayitlar
               SET eskifiyat = @onEk + CONVERT(nvarchar(30), CONVERT(bigint, @eskiYeni)),
                   sitesahibi_indirimi = @firma, evsahibi_indirimi = @evsahibi
             WHERE id = @id;
        END
        ELSE
            UPDATE dbo.kayitlar SET sitesahibi_indirimi = @firma, evsahibi_indirimi = @evsahibi WHERE id = @id;
        FETCH NEXT FROM c INTO @id, @firma, @evsahibi, @bozuk, @eskiYeni, @eskiHam;
    END;
    CLOSE c;
    DEALLOCATE c;
    COMMIT TRANSACTION;
    PRINT N'Yazildi. kayitlar_odeme tutarAktar ile yeniden hesaplandi.';
END
ELSE
    PRINT N'Onizleme (@uygula = 0): hicbir sey yazilmadi.';
