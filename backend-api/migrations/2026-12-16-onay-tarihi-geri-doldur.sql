-- Tek seferlik veri duzeltmesi (migration). Villa entegrasyon sayfasindan secilen sitelerde calistirilacak.
-- Onay tarihi geri doldurma: onayli (dolu.durum = 3) olup onaylanmaTarihi bos olan eski kayitlar.
-- Kaynak sirasi: ilk onay logu (reservations_status_log, current_status = 3), durum_3_tarih, son_durum_guncelleme.
-- Sadece bos olanlar doldurulur (elle duzeltilen tarihe dokunulmaz); tekrar calistirmak guvenli.
-- Yazilan format YYYY-MM-DD (kolon varchar ya da date olabilir). Kolon/tablo yoksa ilgili kaynak atlanir.
-- Hata setup'i durdurmasin diye TRY/CATCH icinde.
IF OBJECT_ID(N'[dbo].[kayitlar]', N'U') IS NOT NULL
    AND OBJECT_ID(N'[dbo].[dolu]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[kayitlar]', N'onaylanmaTarihi') IS NOT NULL
BEGIN
    DECLARE @OnayKaynak nvarchar(max) = N'';
    DECLARE @OnaySql nvarchar(max);

    IF OBJECT_ID(N'[dbo].[reservations_status_log]', N'U') IS NOT NULL
        AND COL_LENGTH(N'[dbo].[reservations_status_log]', N'kayitlarId') IS NOT NULL
        AND COL_LENGTH(N'[dbo].[reservations_status_log]', N'current_status') IS NOT NULL
        AND COL_LENGTH(N'[dbo].[reservations_status_log]', N'createdOn') IS NOT NULL
        SET @OnayKaynak = @OnayKaynak + N'(SELECT MIN(TRY_CONVERT(datetime, r.createdOn)) FROM [dbo].[reservations_status_log] r WHERE r.kayitlarId = k.id AND r.current_status = 3), ';
    IF COL_LENGTH(N'[dbo].[kayitlar]', N'durum_3_tarih') IS NOT NULL
        SET @OnayKaynak = @OnayKaynak + N'TRY_CONVERT(datetime, k.durum_3_tarih), ';
    IF COL_LENGTH(N'[dbo].[kayitlar]', N'son_durum_guncelleme') IS NOT NULL
        SET @OnayKaynak = @OnayKaynak + N'TRY_CONVERT(datetime, k.son_durum_guncelleme), ';

    IF @OnayKaynak <> N''
    BEGIN
        SET @OnaySql = N'
UPDATE k SET onaylanmaTarihi = CONVERT(varchar(10), CAST(COALESCE(' + @OnayKaynak + N'NULL) AS date), 23)
FROM [dbo].[kayitlar] k
WHERE (k.onaylanmaTarihi IS NULL OR LTRIM(RTRIM(CONVERT(varchar(30), k.onaylanmaTarihi))) = N'''')
  AND EXISTS (SELECT 1 FROM [dbo].[dolu] d WHERE d.kayitid = k.id AND d.durum = 3)
  AND COALESCE(' + @OnayKaynak + N'NULL) IS NOT NULL;';
        BEGIN TRY
            EXEC sys.sp_executesql @OnaySql;
        END TRY
        BEGIN CATCH
            PRINT N'onaylanmaTarihi geri doldurma atlandi: ' + ERROR_MESSAGE();
        END CATCH
    END
END;
GO
