IF OBJECT_ID(N'[dbo].[homes]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[homes]', N'gavelBelgeNo') IS NULL
BEGIN
ALTER TABLE [dbo].[homes] ADD [gavelBelgeNo] nvarchar(128) NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[homes]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[homes]', N'tamamlanma_yuzdesi') IS NULL
BEGIN
ALTER TABLE [dbo].[homes] ADD [tamamlanma_yuzdesi] int NULL;
END;
GO

-- Ilan SEO puani (0-100, ilan duzenleme SEO sekmesindeki genel puan). Bkz. src/Support/HomesCompletion.php
IF OBJECT_ID(N'[dbo].[homes]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[homes]', N'seo_yuzdesi') IS NULL
BEGIN
ALTER TABLE [dbo].[homes] ADD [seo_yuzdesi] int NULL;
END;
GO

-- Toplu veri duzenlemedeki toplu silme: villa satiri silinmez, isDeleted = 1 yapilir; panel listelerinde gosterilmez.
-- Mevcut satirlar 0 (silinmemis) olur.
IF OBJECT_ID(N'[dbo].[homes]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[homes]', N'isDeleted') IS NULL
BEGIN
ALTER TABLE [dbo].[homes] ADD [isDeleted] bit NOT NULL CONSTRAINT [DF_homes_isDeleted] DEFAULT (0);
END;
GO

-- One cikan ozellikler: ilan detayinda secilir (homes.onecikan = virgullu id), Tanimlamalar > Villa Ozellikleri'nden yonetilir.
IF OBJECT_ID(N'[dbo].[oneCikanOzellikler]', N'U') IS NULL
BEGIN
CREATE TABLE [dbo].[oneCikanOzellikler]
(
    [id] int IDENTITY(1,1) NOT NULL,
    [baslik] nvarchar(MAX) NULL,
    [siralama] int NULL,
    [aktif] bit NULL,
    CONSTRAINT [PK_oneCikanOzellikler] PRIMARY KEY ([id])
);
END;
GO

IF OBJECT_ID(N'[dbo].[oneCikanOzellikler]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[oneCikanOzellikler]', N'siralama') IS NULL
BEGIN
ALTER TABLE [dbo].[oneCikanOzellikler] ADD [siralama] int NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[oneCikanOzellikler]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[oneCikanOzellikler]', N'aktif') IS NULL
BEGIN
ALTER TABLE [dbo].[oneCikanOzellikler] ADD [aktif] bit NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[homes]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[homes]', N'onecikan') IS NULL
BEGIN
ALTER TABLE [dbo].[homes] ADD [onecikan] nvarchar(MAX) NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[MenuItems]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[MenuItems]', N'resim') IS NULL
BEGIN
ALTER TABLE [dbo].[MenuItems] ADD [resim] nvarchar(255) NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[genel]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[genel]', N'dil') IS NULL
BEGIN
ALTER TABLE [dbo].[genel] ADD [dil] nvarchar(10) NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[genel_s2]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[genel_s2]', N'dil') IS NULL
BEGIN
ALTER TABLE [dbo].[genel_s2] ADD [dil] nvarchar(10) NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[genel_s3]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[genel_s3]', N'dil') IS NULL
BEGIN
ALTER TABLE [dbo].[genel_s3] ADD [dil] nvarchar(10) NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[genel_s4]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[genel_s4]', N'dil') IS NULL
BEGIN
ALTER TABLE [dbo].[genel_s4] ADD [dil] nvarchar(10) NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[genel_s5]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[genel_s5]', N'dil') IS NULL
BEGIN
ALTER TABLE [dbo].[genel_s5] ADD [dil] nvarchar(10) NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[genel_s6]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[genel_s6]', N'dil') IS NULL
BEGIN
ALTER TABLE [dbo].[genel_s6] ADD [dil] nvarchar(10) NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[genel_s7]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[genel_s7]', N'dil') IS NULL
BEGIN
ALTER TABLE [dbo].[genel_s7] ADD [dil] nvarchar(10) NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[defter]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[defter]', N'id') IS NULL
BEGIN
ALTER TABLE [dbo].[defter] ADD [id] int NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[defter]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[defter]', N'rezid') IS NULL
BEGIN
ALTER TABLE [dbo].[defter] ADD [rezid] int NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[destinations]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[destinations]', N'id') IS NULL
BEGIN
ALTER TABLE [dbo].[destinations] ADD [id] int NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[destinations]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[destinations]', N'baslik') IS NULL
BEGIN
ALTER TABLE [dbo].[destinations] ADD [baslik] nvarchar(MAX) NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[destinations]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[destinations]', N'cat') IS NULL
BEGIN
ALTER TABLE [dbo].[destinations] ADD [cat] int NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[dolu]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[dolu]', N'id') IS NULL
BEGIN
ALTER TABLE [dbo].[dolu] ADD [id] int NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[dolu]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[dolu]', N'emlak') IS NULL
BEGIN
ALTER TABLE [dbo].[dolu] ADD [emlak] int NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[dolu]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[dolu]', N'tarih') IS NULL
BEGIN
ALTER TABLE [dbo].[dolu] ADD [tarih] date NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[dolu]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[dolu]', N'tarih2') IS NULL
BEGIN
ALTER TABLE [dbo].[dolu] ADD [tarih2] date NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[dolu]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[dolu]', N'kayitid') IS NULL
BEGIN
ALTER TABLE [dbo].[dolu] ADD [kayitid] int NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[dolu]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[dolu]', N'durum') IS NULL
BEGIN
ALTER TABLE [dbo].[dolu] ADD [durum] int NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[dolu]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[dolu]', N'IsExternal') IS NULL
BEGIN
ALTER TABLE [dbo].[dolu] ADD [IsExternal] bit NULL CONSTRAINT DF_dolu_IsExternal DEFAULT 0;
END;
GO

IF OBJECT_ID(N'[dbo].[dolu]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[dolu]', N'rez_tip') IS NULL
BEGIN
ALTER TABLE [dbo].[dolu] ADD [rez_tip] nvarchar(50) NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[dolu_fake]', N'U') IS NULL
BEGIN
CREATE TABLE [dbo].[dolu_fake]
(
    [id] int IDENTITY(1,1) NOT NULL,
    [emlak] int NULL,
    [tarih] date NULL,
    [tarih2] date NULL,
    [durum] int NULL,
    CONSTRAINT [PK_dolu_fake] PRIMARY KEY ([id])
);
END;
GO

IF OBJECT_ID(N'[dbo].[dolu_fake]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[dolu_fake]', N'id') IS NULL
BEGIN
ALTER TABLE [dbo].[dolu_fake] ADD [id] int NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[dolu_fake]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[dolu_fake]', N'emlak') IS NULL
BEGIN
ALTER TABLE [dbo].[dolu_fake] ADD [emlak] int NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[dolu_fake]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[dolu_fake]', N'tarih2') IS NULL
BEGIN
ALTER TABLE [dbo].[dolu_fake] ADD [tarih2] date NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[dolu_fake]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[dolu_fake]', N'tarih') IS NULL
BEGIN
ALTER TABLE [dbo].[dolu_fake] ADD [tarih] date NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[dolu_fake]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[dolu_fake]', N'durum') IS NULL
BEGIN
ALTER TABLE [dbo].[dolu_fake] ADD [durum] int NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[homes]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[homes]', N'id') IS NULL
BEGIN
ALTER TABLE [dbo].[homes] ADD [id] int NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[homes]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[homes]', N'baslik') IS NULL
BEGIN
ALTER TABLE [dbo].[homes] ADD [baslik] nvarchar(MAX) NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[homes]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[homes]', N'emlak_tipi') IS NULL
BEGIN
ALTER TABLE [dbo].[homes] ADD [emlak_tipi] int NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[homes]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[homes]', N'emlak_bolgesi') IS NULL
BEGIN
ALTER TABLE [dbo].[homes] ADD [emlak_bolgesi] int NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[homes]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[homes]', N'n_emlak_bolgesi') IS NULL
BEGIN
ALTER TABLE [dbo].[homes] ADD [n_emlak_bolgesi] int NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[homes]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[homes]', N'url') IS NULL
BEGIN
ALTER TABLE [dbo].[homes] ADD [url] nvarchar(MAX) NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[homes]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[homes]', N'doviz') IS NULL
BEGIN
ALTER TABLE [dbo].[homes] ADD [doviz] nvarchar(255) NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[homes]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[homes]', N'depozito') IS NULL
BEGIN
ALTER TABLE [dbo].[homes] ADD [depozito] nvarchar(255) NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[homes]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[homes]', N'evsahibi') IS NULL
BEGIN
ALTER TABLE [dbo].[homes] ADD [evsahibi] int NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[homes]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[homes]', N'baslik_s3') IS NULL
BEGIN
ALTER TABLE [dbo].[homes] ADD [baslik_s3] nvarchar(MAX) NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[homes]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[homes]', N'kazancorani') IS NULL
BEGIN
ALTER TABLE [dbo].[homes] ADD [kazancorani] int NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[homes]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[homes]', N'rez_takip_yeri_adi') IS NULL
BEGIN
ALTER TABLE [dbo].[homes] ADD [rez_takip_yeri_adi] nvarchar(250) NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[indirimler]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[indirimler]', N'emlak') IS NULL
BEGIN
ALTER TABLE [dbo].[indirimler] ADD [emlak] int NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[indirimler]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[indirimler]', N'tarih1') IS NULL
BEGIN
ALTER TABLE [dbo].[indirimler] ADD [tarih1] date NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[indirimler]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[indirimler]', N'tarih2') IS NULL
BEGIN
ALTER TABLE [dbo].[indirimler] ADD [tarih2] date NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[indirimler]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[indirimler]', N'oran') IS NULL
BEGIN
ALTER TABLE [dbo].[indirimler] ADD [oran] int NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[indirimler]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[indirimler]', N'site') IS NULL
BEGIN
ALTER TABLE [dbo].[indirimler] ADD [site] int NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[indirimler]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[indirimler]', N'showDate1') IS NULL
BEGIN
ALTER TABLE [dbo].[indirimler] ADD [showDate1] date NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[indirimler]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[indirimler]', N'showDate2') IS NULL
BEGIN
ALTER TABLE [dbo].[indirimler] ADD [showDate2] date NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[indirimler]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[indirimler]', N'sahte_oran') IS NULL
BEGIN
ALTER TABLE [dbo].[indirimler] ADD [sahte_oran] int NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[indirimler]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[indirimler]', N'createdDate') IS NULL
BEGIN
ALTER TABLE [dbo].[indirimler] ADD [createdDate] datetime NULL CONSTRAINT DF_indirimler_createdDate DEFAULT GETDATE();
END;
GO

IF OBJECT_ID(N'[dbo].[indirimler]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[indirimler]', N'vitrin') IS NULL
BEGIN
ALTER TABLE [dbo].[indirimler] ADD [vitrin] bit NULL CONSTRAINT DF_indirimler_vitrin DEFAULT 0;
END;
GO

IF OBJECT_ID(N'[dbo].[indirimler]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[indirimler]', N'discountType') IS NULL
BEGIN
ALTER TABLE [dbo].[indirimler] ADD [discountType] int NULL CONSTRAINT DF_indirimler_discountType DEFAULT 1;
END;
GO

IF OBJECT_ID(N'[dbo].[kanun7464]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[kanun7464]', N'homeId') IS NULL
BEGIN
ALTER TABLE [dbo].[kanun7464] ADD [homeId] int NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[kanun7464]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[kanun7464]', N'gavel') IS NULL
BEGIN
ALTER TABLE [dbo].[kanun7464] ADD [gavel] bit NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[kanun7464]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[kanun7464]', N'belgeSuresiTipi') IS NULL
BEGIN
ALTER TABLE [dbo].[kanun7464] ADD [belgeSuresiTipi] int NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[kanun7464]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[kanun7464]', N'gavelBelgeSahip') IS NULL
BEGIN
ALTER TABLE [dbo].[kanun7464] ADD [gavelBelgeSahip] nvarchar(255) NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[kanun7464]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[kanun7464]', N'gavelIl') IS NULL
BEGIN
ALTER TABLE [dbo].[kanun7464] ADD [gavelIl] nvarchar(255) NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[kanun7464]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[kanun7464]', N'gavelBelgeKonutTip') IS NULL
BEGIN
ALTER TABLE [dbo].[kanun7464] ADD [gavelBelgeKonutTip] nvarchar(255) NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[kanun7464]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[kanun7464]', N'gavelYatakSayi') IS NULL
BEGIN
ALTER TABLE [dbo].[kanun7464] ADD [gavelYatakSayi] nvarchar(100) NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[kanun7464]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[kanun7464]', N'gavelOdaSayi') IS NULL
BEGIN
ALTER TABLE [dbo].[kanun7464] ADD [gavelOdaSayi] nvarchar(100) NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[kanun7464]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[kanun7464]', N'gavelIlce') IS NULL
BEGIN
ALTER TABLE [dbo].[kanun7464] ADD [gavelIlce] nvarchar(255) NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[kanun7464]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[kanun7464]', N'gavelBelgeNo') IS NULL
BEGIN
ALTER TABLE [dbo].[kanun7464] ADD [gavelBelgeNo] nvarchar(255) NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[kanun7464]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[kanun7464]', N'gavelAdres') IS NULL
BEGIN
ALTER TABLE [dbo].[kanun7464] ADD [gavelAdres] nvarchar(max) NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[kanun7464]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[kanun7464]', N'gavelKonutAdet') IS NULL
BEGIN
ALTER TABLE [dbo].[kanun7464] ADD [gavelKonutAdet] nvarchar(255) NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[kanun7464]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[kanun7464]', N'gavelFileName') IS NULL
BEGIN
ALTER TABLE [dbo].[kanun7464] ADD [gavelFileName] nvarchar(200) NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[kanun7464]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[kanun7464]', N'gavelBasvuruNo') IS NULL
BEGIN
ALTER TABLE [dbo].[kanun7464] ADD [gavelBasvuruNo] nvarchar(200) NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[kanun7464]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[kanun7464]', N'gavelBasvuruAdSoyad') IS NULL
BEGIN
ALTER TABLE [dbo].[kanun7464] ADD [gavelBasvuruAdSoyad] nvarchar(150) NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[kanun7464]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[kanun7464]', N'gavelBelgeData') IS NULL
BEGIN
ALTER TABLE [dbo].[kanun7464] ADD [gavelBelgeData] nvarchar(max) NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[kanun7464]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[kanun7464]', N'gavelBelgeDataMin') IS NULL
BEGIN
ALTER TABLE [dbo].[kanun7464] ADD [gavelBelgeDataMin] nvarchar(max) NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[kanun7464]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[kanun7464]', N'gavelKiralamaTakvimi') IS NULL
BEGIN
ALTER TABLE [dbo].[kanun7464] ADD [gavelKiralamaTakvimi] bit NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[kanun7464]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[kanun7464]', N'OzNot') IS NULL
BEGIN
ALTER TABLE [dbo].[kanun7464] ADD [OzNot] nvarchar(max) NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[kanun7464]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[kanun7464]', N'GavelBelgeTipi') IS NULL
BEGIN
ALTER TABLE [dbo].[kanun7464] ADD [GavelBelgeTipi] int NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[kanun7464]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[kanun7464]', N'GavelBelgeSureli') IS NULL
BEGIN
ALTER TABLE [dbo].[kanun7464] ADD [GavelBelgeSureli] int NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[kanun7464]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[kanun7464]', N'belgeSahibiUnvani') IS NULL
BEGIN
ALTER TABLE [dbo].[kanun7464] ADD [belgeSahibiUnvani] nvarchar(500) NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[kanun7464]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[kanun7464]', N'isSavedToApi') IS NULL
BEGIN
ALTER TABLE [dbo].[kanun7464] ADD [isSavedToApi] bit NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[kayitlar]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[kayitlar]', N'id') IS NULL
BEGIN
ALTER TABLE [dbo].[kayitlar] ADD [id] int NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[kayitlar]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[kayitlar]', N'adi') IS NULL
BEGIN
ALTER TABLE [dbo].[kayitlar] ADD [adi] nvarchar(MAX) NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[kayitlar]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[kayitlar]', N'islem_tarihi') IS NULL
BEGIN
ALTER TABLE [dbo].[kayitlar] ADD [islem_tarihi] smalldatetime NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[kayitlar]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[kayitlar]', N'son_durum_guncelleme') IS NULL
BEGIN
ALTER TABLE [dbo].[kayitlar] ADD [son_durum_guncelleme] datetime NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[sezonlar]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[sezonlar]', N'id') IS NULL
BEGIN
ALTER TABLE [dbo].[sezonlar] ADD [id] int NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[kayitlar]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[kayitlar]', N'kayit_durum') IS NULL
BEGIN
ALTER TABLE [dbo].[kayitlar] ADD [kayit_durum] int NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[kayitlar]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[kayitlar]', N'tutar') IS NULL
BEGIN
ALTER TABLE [dbo].[kayitlar] ADD [tutar] money NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[homes]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[homes]', N'evkodu') IS NULL
BEGIN
ALTER TABLE [dbo].[homes] ADD [evkodu] nvarchar(255) NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[sonDakika]', N'U') IS NULL
BEGIN
CREATE TABLE [dbo].[sonDakika]
(
    [id] int IDENTITY(1,1) NOT NULL,
    [sezon] nvarchar(MAX) NULL,
    [fiyat] int NULL,
    [tarih1] nvarchar(MAX) NULL,
    [tarih2] nvarchar(MAX) NULL,
    [islem_id] int NULL,
    [site] int NULL,
    CONSTRAINT [PK_sonDakika_1] PRIMARY KEY ([id])
);
END;
GO

IF OBJECT_ID(N'[dbo].[sonDakika]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[sonDakika]', N'sezon') IS NULL
BEGIN
ALTER TABLE [dbo].[sonDakika] ADD [sezon] nvarchar(MAX) NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[sonDakika]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[sonDakika]', N'fiyat') IS NULL
BEGIN
ALTER TABLE [dbo].[sonDakika] ADD [fiyat] int NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[sonDakika]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[sonDakika]', N'tarih1') IS NULL
BEGIN
ALTER TABLE [dbo].[sonDakika] ADD [tarih1] nvarchar(MAX) NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[kayitlar]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[kayitlar]', N'saat') IS NULL
BEGIN
ALTER TABLE [dbo].[kayitlar] ADD [saat] nvarchar(MAX) NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[kayitlar]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[kayitlar]', N'odeme') IS NULL
BEGIN
ALTER TABLE [dbo].[kayitlar] ADD [odeme] int NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[kayitlar]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[kayitlar]', N'musteri') IS NULL
BEGIN
ALTER TABLE [dbo].[kayitlar] ADD [musteri] nvarchar(MAX) NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[kayitlar]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[kayitlar]', N'rez_tarihi') IS NULL
BEGIN
ALTER TABLE [dbo].[kayitlar] ADD [rez_tarihi] date NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[kayitlar]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[kayitlar]', N'gelecek_tarih') IS NULL
BEGIN
ALTER TABLE [dbo].[kayitlar] ADD [gelecek_tarih] date NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[kayitlar]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[kayitlar]', N'toplam_tutar') IS NULL
BEGIN
ALTER TABLE [dbo].[kayitlar] ADD [toplam_tutar] nvarchar(255) NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[kayitlar]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[kayitlar]', N'on_odeme') IS NULL
BEGIN
ALTER TABLE [dbo].[kayitlar] ADD [on_odeme] nvarchar(255) NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[kayitlar]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[kayitlar]', N'kalan') IS NULL
BEGIN
ALTER TABLE [dbo].[kayitlar] ADD [kalan] nvarchar(255) NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[kayitlar]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[kayitlar]', N'temizlik') IS NULL
BEGIN
ALTER TABLE [dbo].[kayitlar] ADD [temizlik] nvarchar(MAX) NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[kayitlar]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[kayitlar]', N'email') IS NULL
BEGIN
ALTER TABLE [dbo].[kayitlar] ADD [email] nvarchar(MAX) NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[kayitlar]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[kayitlar]', N'telefon') IS NULL
BEGIN
ALTER TABLE [dbo].[kayitlar] ADD [telefon] nvarchar(MAX) NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[kayitlar]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[kayitlar]', N'tur') IS NULL
BEGIN
ALTER TABLE [dbo].[kayitlar] ADD [tur] int NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[kayitlar]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[kayitlar]', N'doviz') IS NULL
BEGIN
ALTER TABLE [dbo].[kayitlar] ADD [doviz] nvarchar(50) NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[kayitlar]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[kayitlar]', N'gonderildi') IS NULL
BEGIN
ALTER TABLE [dbo].[kayitlar] ADD [gonderildi] bit NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[kayitlar]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[kayitlar]', N'kur') IS NULL
BEGIN
ALTER TABLE [dbo].[kayitlar] ADD [kur] money NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[kayitlar]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[kayitlar]', N'site') IS NULL
BEGIN
ALTER TABLE [dbo].[kayitlar] ADD [site] int NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[kayitlar]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[kayitlar]', N'evid') IS NULL
BEGIN
ALTER TABLE [dbo].[kayitlar] ADD [evid] int NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[kayitlar]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[kayitlar]', N'satis_kanallari_id') IS NULL
BEGIN
ALTER TABLE [dbo].[kayitlar] ADD [satis_kanallari_id] int NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[kayitlar]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[kayitlar]', N'oznot') IS NULL
BEGIN
ALTER TABLE [dbo].[kayitlar] ADD [oznot] nvarchar(MAX) NULL;
END;
GO

-- Kasa raporu: ev sahibine odendi mi (vv / ovillam panel odemeraporsayfasi). garantivillam panelinde yoktu (05.11).
IF OBJECT_ID(N'[dbo].[kayitlar]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[kayitlar]', N'odendi') IS NULL
BEGIN
ALTER TABLE [dbo].[kayitlar] ADD [odendi] bit NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[kayitlar]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[kayitlar]', N'arandi') IS NULL
BEGIN
ALTER TABLE [dbo].[kayitlar] ADD [arandi] bit NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[kayitlar]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[kayitlar]', N'sozlesme') IS NULL
BEGIN
ALTER TABLE [dbo].[kayitlar] ADD [sozlesme] bit NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[kayitlar]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[kayitlar]', N'promotionCode') IS NULL
BEGIN
ALTER TABLE [dbo].[kayitlar] ADD [promotionCode] nvarchar(20) NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[kayitlar]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[kayitlar]', N'kazancorani') IS NULL
BEGIN
ALTER TABLE [dbo].[kayitlar] ADD [kazancorani] int NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[kayitlar]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[kayitlar]', N'ulkekodu') IS NULL
BEGIN
ALTER TABLE [dbo].[kayitlar] ADD [ulkekodu] int NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[kayitlar]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[kayitlar]', N'kar') IS NULL
BEGIN
ALTER TABLE [dbo].[kayitlar] ADD [kar] nvarchar(50) NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[kayitlar]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[kayitlar]', N'maliyet') IS NULL
BEGIN
ALTER TABLE [dbo].[kayitlar] ADD [maliyet] nvarchar(50) NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[kayitlar]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[kayitlar]', N'btrans_iban') IS NULL
BEGIN
ALTER TABLE [dbo].[kayitlar] ADD [btrans_iban] nvarchar(255) NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[kayitlar]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[kayitlar]', N'btrans_odeme_bilgisi') IS NULL
BEGIN
ALTER TABLE [dbo].[kayitlar] ADD [btrans_odeme_bilgisi] int NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[kayitlar]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[kayitlar]', N'btrans_odeme_yontemi') IS NULL
BEGIN
ALTER TABLE [dbo].[kayitlar] ADD [btrans_odeme_yontemi] int NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[kayitlar]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[kayitlar]', N'iyzico_odeme') IS NULL
BEGIN
ALTER TABLE [dbo].[kayitlar] ADD [iyzico_odeme] bit NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[kayitlar]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[kayitlar]', N'MigrationStatus') IS NULL
BEGIN
ALTER TABLE [dbo].[kayitlar] ADD [MigrationStatus] bit NOT NULL CONSTRAINT [DF_kayitlar_MigrationStatus] DEFAULT 0;
END;
GO

IF OBJECT_ID(N'[dbo].[kisi_bilgileri]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[kisi_bilgileri]', N'id') IS NULL
BEGIN
ALTER TABLE [dbo].[kisi_bilgileri] ADD [id] int NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[kisi_bilgileri]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[kisi_bilgileri]', N'siparis_kodu') IS NULL
BEGIN
ALTER TABLE [dbo].[kisi_bilgileri] ADD [siparis_kodu] int NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[kullanici]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[kullanici]', N'id') IS NULL
BEGIN
ALTER TABLE [dbo].[kullanici] ADD [id] int NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[kullanici]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[kullanici]', N'tel') IS NULL
BEGIN
ALTER TABLE [dbo].[kullanici] ADD [tel] nvarchar(255) NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[kullanici]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[kullanici]', N'ad') IS NULL
BEGIN
ALTER TABLE [dbo].[kullanici] ADD [ad] nvarchar(max) NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[kullanici]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[kullanici]', N'soyad') IS NULL
BEGIN
ALTER TABLE [dbo].[kullanici] ADD [soyad] nvarchar(max) NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[kullanici]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[kullanici]', N'email') IS NULL
BEGIN
ALTER TABLE [dbo].[kullanici] ADD [email] nvarchar(max) NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[kullanici]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[kullanici]', N'yetki') IS NULL
BEGIN
ALTER TABLE [dbo].[kullanici] ADD [yetki] int NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[kullanici]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[kullanici]', N'tc') IS NULL
BEGIN
ALTER TABLE [dbo].[kullanici] ADD [tc] nvarchar(100) NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[kullanici]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[kullanici]', N'vkTuru') IS NULL
BEGIN
ALTER TABLE [dbo].[kullanici] ADD [vkTuru] int NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[kullanici]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[kullanici]', N'vkUnvan') IS NULL
BEGIN
ALTER TABLE [dbo].[kullanici] ADD [vkUnvan] nvarchar(250) NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[kullanici]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[kullanici]', N'vkN') IS NULL
BEGIN
ALTER TABLE [dbo].[kullanici] ADD [vkN] nvarchar(50) NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[kullanici]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[kullanici]', N'adres') IS NULL
BEGIN
ALTER TABLE [dbo].[kullanici] ADD [adres] nvarchar(max) NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[hesaplar]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[hesaplar]', N'kullanici') IS NULL
BEGIN
ALTER TABLE [dbo].[hesaplar] ADD [kullanici] int NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[hesaplar]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[hesaplar]', N'hesap_adi') IS NULL
BEGIN
ALTER TABLE [dbo].[hesaplar] ADD [hesap_adi] nvarchar(max) NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[hesaplar]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[hesaplar]', N'iban') IS NULL
BEGIN
ALTER TABLE [dbo].[hesaplar] ADD [iban] nvarchar(max) NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[kullanici_log_kaydi]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[kullanici_log_kaydi]', N'kullanici_id') IS NULL
BEGIN
ALTER TABLE [dbo].[kullanici_log_kaydi] ADD [kullanici_id] int NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[kullanici_log_kaydi]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[kullanici_log_kaydi]', N'degisiklikler') IS NULL
BEGIN
ALTER TABLE [dbo].[kullanici_log_kaydi] ADD [degisiklikler] nvarchar(max) NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[mesafeler]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[mesafeler]', N'id') IS NULL
BEGIN
ALTER TABLE [dbo].[mesafeler] ADD [id] int NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[mesafeler]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[mesafeler]', N'baslik') IS NULL
BEGIN
ALTER TABLE [dbo].[mesafeler] ADD [baslik] nvarchar(MAX) NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[mesafelerValues]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[mesafelerValues]', N'mesafelerId') IS NULL
BEGIN
ALTER TABLE [dbo].[mesafelerValues] ADD [mesafelerId] int NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[mesafelerValues]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[mesafelerValues]', N'homesId') IS NULL
BEGIN
ALTER TABLE [dbo].[mesafelerValues] ADD [homesId] int NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[odalar]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[odalar]', N'id') IS NULL
BEGIN
ALTER TABLE [dbo].[odalar] ADD [id] int NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[odalarValues]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[odalarValues]', N'homesId') IS NULL
BEGIN
ALTER TABLE [dbo].[odalarValues] ADD [homesId] int NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[odalarValues]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[odalarValues]', N'odalarId') IS NULL
BEGIN
ALTER TABLE [dbo].[odalarValues] ADD [odalarId] int NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[rate]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[rate]', N'CurrencyName') IS NULL
BEGIN
ALTER TABLE [dbo].[rate] ADD [CurrencyName] nvarchar(255) NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[redirects]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[redirects]', N'teklifId') IS NULL
BEGIN
ALTER TABLE [dbo].[redirects] ADD [teklifId] int NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[redirects]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[redirects]', N'expiredDate') IS NULL
BEGIN
ALTER TABLE [dbo].[redirects] ADD [expiredDate] datetime NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[redirects]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[redirects]', N'expiredMode') IS NULL
BEGIN
ALTER TABLE [dbo].[redirects] ADD [expiredMode] int NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[rules]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[rules]', N'id') IS NULL
BEGIN
ALTER TABLE [dbo].[rules] ADD [id] int NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[rulesruletypes]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[rulesruletypes]', N'ruletypes') IS NULL
BEGIN
ALTER TABLE [dbo].[rulesruletypes] ADD [ruletypes] int NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[rulesruletypes]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[rulesruletypes]', N'value') IS NULL
BEGIN
ALTER TABLE [dbo].[rulesruletypes] ADD [value] varchar(500) NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[ruletypes]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[ruletypes]', N'id') IS NULL
BEGIN
ALTER TABLE [dbo].[ruletypes] ADD [id] int NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[satis_kanallari]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[satis_kanallari]', N'id') IS NULL
BEGIN
ALTER TABLE [dbo].[satis_kanallari] ADD [id] int NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[satis_kanallari]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[satis_kanallari]', N'baslik') IS NULL
BEGIN
ALTER TABLE [dbo].[satis_kanallari] ADD [baslik] nvarchar(MAX) NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[sezonlar]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[sezonlar]', N'fiyat') IS NULL
BEGIN
ALTER TABLE [dbo].[sezonlar] ADD [fiyat] int NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[sezonlar]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[sezonlar]', N'tarih1') IS NULL
BEGIN
ALTER TABLE [dbo].[sezonlar] ADD [tarih1] nvarchar(10) NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[sezonlar]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[sezonlar]', N'tarih2') IS NULL
BEGIN
ALTER TABLE [dbo].[sezonlar] ADD [tarih2] nvarchar(10) NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[sezonlar]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[sezonlar]', N'islem') IS NULL
BEGIN
ALTER TABLE [dbo].[sezonlar] ADD [islem] nvarchar(20) NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[sezonlar]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[sezonlar]', N'islem_id') IS NULL
BEGIN
ALTER TABLE [dbo].[sezonlar] ADD [islem_id] int NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[sezonlar]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[sezonlar]', N'site') IS NULL
BEGIN
ALTER TABLE [dbo].[sezonlar] ADD [site] int NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[sites]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[sites]', N'id') IS NULL
BEGIN
ALTER TABLE [dbo].[sites] ADD [id] int NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[sonDakika]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[sonDakika]', N'tarih2') IS NULL
BEGIN
ALTER TABLE [dbo].[sonDakika] ADD [tarih2] nvarchar(MAX) NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[sonDakika]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[sonDakika]', N'islem_id') IS NULL
BEGIN
ALTER TABLE [dbo].[sonDakika] ADD [islem_id] int NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[sonDakika]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[sonDakika]', N'site') IS NULL
BEGIN
ALTER TABLE [dbo].[sonDakika] ADD [site] int NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[teklifler]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[teklifler]', N'id') IS NULL
BEGIN
ALTER TABLE [dbo].[teklifler] ADD [id] int NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[teklifler]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[teklifler]', N'isim') IS NULL
BEGIN
ALTER TABLE [dbo].[teklifler] ADD [isim] nvarchar(50) NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[teklifler]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[teklifler]', N'email') IS NULL
BEGIN
ALTER TABLE [dbo].[teklifler] ADD [email] nvarchar(50) NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[teklifler]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[teklifler]', N'telefon') IS NULL
BEGIN
ALTER TABLE [dbo].[teklifler] ADD [telefon] nvarchar(50) NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[teklifler]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[teklifler]', N'kisi') IS NULL
BEGIN
ALTER TABLE [dbo].[teklifler] ADD [kisi] int NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[teklifler]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[teklifler]', N'parametreler') IS NULL
BEGIN
ALTER TABLE [dbo].[teklifler] ADD [parametreler] nvarchar(MAX) NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[teklifler]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[teklifler]', N'createdOn') IS NULL
BEGIN
ALTER TABLE [dbo].[teklifler] ADD [createdOn] smalldatetime NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[teklifler]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[teklifler]', N'site') IS NULL
BEGIN
ALTER TABLE [dbo].[teklifler] ADD [site] int NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[teklifler]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[teklifler]', N'link') IS NULL
BEGIN
ALTER TABLE [dbo].[teklifler] ADD [link] nvarchar(MAX) NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[tip]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[tip]', N'id') IS NULL
BEGIN
ALTER TABLE [dbo].[tip] ADD [id] int NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[tip]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[tip]', N'cat') IS NULL
BEGIN
ALTER TABLE [dbo].[tip] ADD [cat] int NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[tip]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[tip]', N'aktif') IS NULL
BEGIN
ALTER TABLE [dbo].[tip] ADD [aktif] bit NULL;
END;
GO

IF OBJECT_ID(N'[Finance].[Currency]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[Finance].[Currency]', N'CurrencyId') IS NULL
BEGIN
ALTER TABLE [Finance].[Currency] ADD [CurrencyId] tinyint NULL;
END;
GO

IF OBJECT_ID(N'[Finance].[Currency]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[Finance].[Currency]', N'CurrencyName') IS NULL
BEGIN
ALTER TABLE [Finance].[Currency] ADD [CurrencyName] nvarchar(20) NULL;
END;
GO

IF OBJECT_ID(N'[Finance].[Currency]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[Finance].[Currency]', N'Symbol') IS NULL
BEGIN
ALTER TABLE [Finance].[Currency] ADD [Symbol] nvarchar(3) NULL;
END;
GO

IF OBJECT_ID(N'[Finance].[RateDetail]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[Finance].[RateDetail]', N'RateId') IS NULL
BEGIN
ALTER TABLE [Finance].[RateDetail] ADD [RateId] bigint NULL;
END;
GO

IF OBJECT_ID(N'[Finance].[RateDetail]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[Finance].[RateDetail]', N'FromCurrencyId') IS NULL
BEGIN
ALTER TABLE [Finance].[RateDetail] ADD [FromCurrencyId] tinyint NULL;
END;
GO

IF OBJECT_ID(N'[Finance].[RateDetail]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[Finance].[RateDetail]', N'ToCurrencyId') IS NULL
BEGIN
ALTER TABLE [Finance].[RateDetail] ADD [ToCurrencyId] tinyint NULL;
END;
GO

IF OBJECT_ID(N'[Finance].[RateDetail]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[Finance].[RateDetail]', N'Buy') IS NULL
BEGIN
ALTER TABLE [Finance].[RateDetail] ADD [Buy] decimal(18,6) NULL;
END;
GO

IF OBJECT_ID(N'[KiralamaTakvimi].[CalendarHomes]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[KiralamaTakvimi].[CalendarHomes]', N'homesId') IS NULL
BEGIN
ALTER TABLE [KiralamaTakvimi].[CalendarHomes] ADD [homesId] int NULL;
END;
GO

IF OBJECT_ID(N'[KiralamaTakvimi].[CalendarHomes]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[KiralamaTakvimi].[CalendarHomes]', N'EstateId') IS NULL
BEGIN
ALTER TABLE [KiralamaTakvimi].[CalendarHomes] ADD [EstateId] int NULL;
END;
GO

IF OBJECT_ID(N'[KiralamaTakvimi].[CalendarHomes]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[KiralamaTakvimi].[CalendarHomes]', N'RoomType') IS NULL
BEGIN
ALTER TABLE [KiralamaTakvimi].[CalendarHomes] ADD [RoomType] int NULL;
END;
GO

IF OBJECT_ID(N'[KiralamaTakvimi].[HotelAvailabilityRooms]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[KiralamaTakvimi].[HotelAvailabilityRooms]', N'Date') IS NULL
BEGIN
ALTER TABLE [KiralamaTakvimi].[HotelAvailabilityRooms] ADD [Date] date NULL;
END;
GO

IF OBJECT_ID(N'[KiralamaTakvimi].[HotelAvailabilityRooms]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[KiralamaTakvimi].[HotelAvailabilityRooms]', N'RoomCount') IS NULL
BEGIN
ALTER TABLE [KiralamaTakvimi].[HotelAvailabilityRooms] ADD [RoomCount] int NULL;
END;
GO

IF OBJECT_ID(N'[KiralamaTakvimi].[HotelAvailabilityRooms]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[KiralamaTakvimi].[HotelAvailabilityRooms]', N'EstateId') IS NULL
BEGIN
ALTER TABLE [KiralamaTakvimi].[HotelAvailabilityRooms] ADD [EstateId] int NULL;
END;
GO

IF OBJECT_ID(N'[KiralamaTakvimi].[HotelAvailabilityRooms]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[KiralamaTakvimi].[HotelAvailabilityRooms]', N'IsClosed') IS NULL
BEGIN
ALTER TABLE [KiralamaTakvimi].[HotelAvailabilityRooms] ADD [IsClosed] bit NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[havuztanimlamari]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[havuztanimlamari]', N'id') IS NULL
BEGIN
ALTER TABLE [dbo].[havuztanimlamari] ADD [id] int NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[havuztanimlamari]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[havuztanimlamari]', N'homesId') IS NULL
BEGIN
ALTER TABLE [dbo].[havuztanimlamari] ADD [homesId] int NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[havuztanimlamari]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[havuztanimlamari]', N'tipId') IS NULL
BEGIN
ALTER TABLE [dbo].[havuztanimlamari] ADD [tipId] int NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[havuztanimlamari]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[havuztanimlamari]', N'deger') IS NULL
BEGIN
ALTER TABLE [dbo].[havuztanimlamari] ADD [deger] nvarchar(255) NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[havuztanimlamari]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[havuztanimlamari]', N'havuzTipiId') IS NULL
BEGIN
ALTER TABLE [dbo].[havuztanimlamari] ADD [havuzTipiId] int NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[havuztanimlamari]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[havuztanimlamari]', N'uzunluk') IS NULL
BEGIN
ALTER TABLE [dbo].[havuztanimlamari] ADD [uzunluk] nvarchar(255) NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[havuztanimlamari]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[havuztanimlamari]', N'genislik') IS NULL
BEGIN
ALTER TABLE [dbo].[havuztanimlamari] ADD [genislik] nvarchar(255) NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[havuztanimlamari]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[havuztanimlamari]', N'derinlik') IS NULL
BEGIN
ALTER TABLE [dbo].[havuztanimlamari] ADD [derinlik] nvarchar(255) NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[havuztanimlamari]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[havuztanimlamari]', N'tamKorunakli') IS NULL
BEGIN
ALTER TABLE [dbo].[havuztanimlamari] ADD [tamKorunakli] nvarchar(255) NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[havuztanimlamari]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[havuztanimlamari]', N'isitma') IS NULL
BEGIN
ALTER TABLE [dbo].[havuztanimlamari] ADD [isitma] bit NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[havuztipitanimlari]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[havuztipitanimlari]', N'id') IS NULL
BEGIN
ALTER TABLE [dbo].[havuztipitanimlari] ADD [id] int NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[havuztipitanimlari]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[havuztipitanimlari]', N'baslik') IS NULL
BEGIN
ALTER TABLE [dbo].[havuztipitanimlari] ADD [baslik] nvarchar(100) NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[homes]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[homes]', N'resim') IS NULL
BEGIN
ALTER TABLE [dbo].[homes] ADD [resim] nvarchar(MAX) NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[homes]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[homes]', N'aktif') IS NULL
BEGIN
ALTER TABLE [dbo].[homes] ADD [aktif] bit NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[homes]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[homes]', N'template') IS NULL
BEGIN
ALTER TABLE [dbo].[homes] ADD [template] bit NOT NULL
    CONSTRAINT [DF_homes_template] DEFAULT 0;
END;
GO

IF OBJECT_ID(N'[dbo].[homes]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[homes]', N'hasar') IS NULL
BEGIN
ALTER TABLE [dbo].[homes] ADD [hasar] nvarchar(255) NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[homes]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[homes]', N'kur') IS NULL
BEGIN
ALTER TABLE [dbo].[homes] ADD [kur] money NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[homes]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[homes]', N'sitemap') IS NULL
BEGIN
ALTER TABLE [dbo].[homes] ADD [sitemap] bit NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[HomesExtraPayments]', N'U') IS NULL
BEGIN
CREATE TABLE [dbo].[HomesExtraPayments]
(
    [id] int IDENTITY(1,1) NOT NULL,
    [amount] int NULL,
    [start_date] date NULL,
    [end_date] date NULL,
    [price] int NULL,
    [homesId] int NULL,
    [title] nvarchar(150) NULL,
    [CurrencyId] tinyint NULL,
    [title_s2] nvarchar(150) NULL,
    [Type] tinyint NULL,
    [IsOptional] bit NULL CONSTRAINT [DF_HomesExtraPayments_IsOptional] DEFAULT 1,
    [ChargeNightLimit] int NULL,
    CONSTRAINT [PK_HomesExtraPayments] PRIMARY KEY ([id])
);
END;
GO

IF OBJECT_ID(N'[dbo].[HomesExtraPayments]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[HomesExtraPayments]', N'id') IS NULL
BEGIN
ALTER TABLE [dbo].[HomesExtraPayments] ADD [id] int NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[HomesExtraPayments]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[HomesExtraPayments]', N'amount') IS NULL
BEGIN
ALTER TABLE [dbo].[HomesExtraPayments] ADD [amount] int NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[HomesExtraPayments]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[HomesExtraPayments]', N'start_date') IS NULL
BEGIN
ALTER TABLE [dbo].[HomesExtraPayments] ADD [start_date] date NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[HomesExtraPayments]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[HomesExtraPayments]', N'end_date') IS NULL
BEGIN
ALTER TABLE [dbo].[HomesExtraPayments] ADD [end_date] date NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[HomesExtraPayments]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[HomesExtraPayments]', N'homesId') IS NULL
BEGIN
ALTER TABLE [dbo].[HomesExtraPayments] ADD [homesId] int NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[HomesExtraPayments]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[HomesExtraPayments]', N'title') IS NULL
BEGIN
ALTER TABLE [dbo].[HomesExtraPayments] ADD [title] nvarchar(150) NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[HomesExtraPayments]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[HomesExtraPayments]', N'CurrencyId') IS NULL
BEGIN
ALTER TABLE [dbo].[HomesExtraPayments] ADD [CurrencyId] tinyint NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[HomesExtraPayments]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[HomesExtraPayments]', N'Type') IS NULL
BEGIN
ALTER TABLE [dbo].[HomesExtraPayments] ADD [Type] tinyint NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[HomesExtraPayments]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[HomesExtraPayments]', N'IsOptional') IS NULL
BEGIN
ALTER TABLE [dbo].[HomesExtraPayments] ADD [IsOptional] bit NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[HomesExtraPayments]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[HomesExtraPayments]', N'ChargeNightLimit') IS NULL
BEGIN
ALTER TABLE [dbo].[HomesExtraPayments] ADD [ChargeNightLimit] int NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[promotionCodes]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[promotionCodes]', N'startDate') IS NULL
BEGIN
ALTER TABLE [dbo].[promotionCodes] ADD [startDate] date NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[promotionCodes]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[promotionCodes]', N'endDate') IS NULL
BEGIN
ALTER TABLE [dbo].[promotionCodes] ADD [endDate] date NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[promotionCodes]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[promotionCodes]', N'code') IS NULL
BEGIN
ALTER TABLE [dbo].[promotionCodes] ADD [code] nvarchar(20) NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[promotionCodes]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[promotionCodes]', N'stock') IS NULL
BEGIN
ALTER TABLE [dbo].[promotionCodes] ADD [stock] int NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[promotionCodes]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[promotionCodes]', N'isPrice') IS NULL
BEGIN
ALTER TABLE [dbo].[promotionCodes] ADD [isPrice] bit NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[promotionCodes]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[promotionCodes]', N'value') IS NULL
BEGIN
ALTER TABLE [dbo].[promotionCodes] ADD [value] int NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[sezonlar]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[sezonlar]', N'gece') IS NULL
BEGIN
ALTER TABLE [dbo].[sezonlar] ADD [gece] int NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[sezonlar]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[sezonlar]', N'temizlikgece') IS NULL
BEGIN
ALTER TABLE [dbo].[sezonlar] ADD [temizlikgece] int NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[sezonlar]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[sezonlar]', N'temizlikFiyat') IS NULL
BEGIN
ALTER TABLE [dbo].[sezonlar] ADD [temizlikFiyat] int NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[sezonlar]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[sezonlar]', N'isitmaFiyat') IS NULL
BEGIN
ALTER TABLE [dbo].[sezonlar] ADD [isitmaFiyat] int NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[sezonlar]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[sezonlar]', N'isitmaHizmetDisi') IS NULL
BEGIN
ALTER TABLE [dbo].[sezonlar] ADD [isitmaHizmetDisi] bit NULL;
END;
GO

IF OBJECT_ID(N'[Finance].[Currency]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[Finance].[Currency]', N'CurrencyCode') IS NULL
BEGIN
ALTER TABLE [Finance].[Currency] ADD [CurrencyCode] nvarchar(50) NULL;
END;
GO

-- CurrencyCode yeni eklendiyse bos kalir; panel (reservation-update ek ucretler) ISO kodu okur (kayakoy, 16.12.2026).
IF OBJECT_ID(N'[Finance].[Currency]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[Finance].[Currency]', N'CurrencyCode') IS NOT NULL
BEGIN
EXEC(N'UPDATE [Finance].[Currency]
       SET [CurrencyCode] = CASE LOWER([CurrencyName])
                              WHEN N''tl''    THEN N''TRY''
                              WHEN N''dolar'' THEN N''USD''
                              WHEN N''euro''  THEN N''EUR''
                              WHEN N''pound'' THEN N''GBP''
                              ELSE [CurrencyCode] END
       WHERE ISNULL([CurrencyCode], N'''') = N'''';');
END;
GO

-- Rezervasyon ek ucretleri: panel INSERT/UPDATE'te CurrencyId + CurrencyCode yazar (ReservationUpdateController).
IF OBJECT_ID(N'[Reservation].[ReservationExtraPayments]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[Reservation].[ReservationExtraPayments]', N'CurrencyId') IS NULL
BEGIN
ALTER TABLE [Reservation].[ReservationExtraPayments] ADD [CurrencyId] tinyint NULL;
END;
GO

IF OBJECT_ID(N'[Reservation].[ReservationExtraPayments]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[Reservation].[ReservationExtraPayments]', N'CurrencyCode') IS NULL
BEGIN
ALTER TABLE [Reservation].[ReservationExtraPayments] ADD [CurrencyCode] nvarchar(50) NULL;
END;
GO

IF OBJECT_ID(N'[Finance].[Rate]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[Finance].[Rate]', N'RateId') IS NULL
BEGIN
ALTER TABLE [Finance].[Rate] ADD [RateId] bigint NULL;
END;
GO

IF OBJECT_ID(N'[KiralamaTakvimi].[CalendarHomes]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[KiralamaTakvimi].[CalendarHomes]', N'BookableDirectly') IS NULL
BEGIN
ALTER TABLE [KiralamaTakvimi].[CalendarHomes] ADD [BookableDirectly] bit NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[kayitlar]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[kayitlar]', N'onaylanmaTarihi2') IS NULL
BEGIN
ALTER TABLE [dbo].[kayitlar] ADD [onaylanmaTarihi2] date NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[blockList]', N'U') IS NULL
BEGIN
CREATE TABLE [dbo].[blockList]
(
    [id]           int IDENTITY(1,1) NOT NULL
    CONSTRAINT [PK_blockList] PRIMARY KEY,
    [ip]           nvarchar(200) NULL,
    [minute]       int NULL,
    [createdDate]  datetime NULL
    CONSTRAINT [DF_blockList_createdDate] DEFAULT GETDATE(),
    [modifiedDate] datetime NULL
    CONSTRAINT [DF_blockList_modifiedDate] DEFAULT GETDATE()
    );
END;
GO

IF OBJECT_ID(N'[dbo].[GuestWelcomeMessages]', N'U') IS NULL
BEGIN
CREATE TABLE [dbo].[GuestWelcomeMessages]
(
    [rezid] int NOT NULL,
    [HosgeldinMesaji] nvarchar(MAX) NOT NULL
    CONSTRAINT [DF_GuestWelcomeMessages_HosgeldinMesaji] DEFAULT N'Hoşgeldin Mesajı'
    );
END;
GO

IF OBJECT_ID(N'[dbo].[GuestWelcomeMessages]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[GuestWelcomeMessages]', N'rezid') IS NULL
BEGIN
ALTER TABLE [dbo].[GuestWelcomeMessages] ADD [rezid] int NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[GuestWelcomeMessages]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[GuestWelcomeMessages]', N'HosgeldinMesaji') IS NULL
BEGIN
ALTER TABLE [dbo].[GuestWelcomeMessages] ADD [HosgeldinMesaji] nvarchar(MAX) NOT NULL
    CONSTRAINT [DF_GuestWelcomeMessages_HosgeldinMesaji_Add] DEFAULT N'Hoşgeldin Mesajı';
END;
GO

IF OBJECT_ID(N'[dbo].[GuestWelcomeMessages]', N'U') IS NOT NULL
    AND NOT EXISTS (
        SELECT 1
        FROM sys.indexes
        WHERE name = N'UX_GuestWelcomeMessages_rezid'
          AND object_id = OBJECT_ID(N'[dbo].[GuestWelcomeMessages]')
    )
BEGIN
CREATE UNIQUE INDEX [UX_GuestWelcomeMessages_rezid]
    ON [dbo].[GuestWelcomeMessages] ([rezid])
    WHERE [rezid] IS NOT NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[islem_kaydi]', N'U') IS NULL
BEGIN
CREATE TABLE [dbo].[islem_kaydi]
(
    [id] int IDENTITY(1,1) NOT NULL
    CONSTRAINT [PK_islem_kaydi] PRIMARY KEY,
    [userName] nvarchar(250) NULL,
    [name] nvarchar(150) NULL,
    [createdDate] datetime NULL
    CONSTRAINT [DF_islem_kaydi_createdDate] DEFAULT GETDATE(),
    [cat] int NULL,
    [description] nvarchar(250) NULL,
    [d_id] int NULL
);
END;
GO

IF OBJECT_ID('dbo.HomesExtraPaymentTypes', 'U') IS NULL
BEGIN
CREATE TABLE dbo.HomesExtraPaymentTypes
(
    ExtraPaymentTypeId smallint IDENTITY(1,1) NOT NULL CONSTRAINT PK_HomesExtraPaymentTypes PRIMARY KEY,
    Code nvarchar(64) NOT NULL,
    Name nvarchar(255) NOT NULL,
    HomeColumnBase nvarchar(64) NOT NULL,
    IsDeleted bit NOT NULL CONSTRAINT DF_HomesExtraPaymentTypes_IsDeleted DEFAULT 0,
    IsIncluded bit NOT NULL CONSTRAINT DF_HomesExtraPaymentTypes_IsIncluded DEFAULT 0
);
END;
GO

IF NOT EXISTS (
    SELECT 1
    FROM sys.indexes
    WHERE name = 'UX_HomesExtraPaymentTypes_Code'
      AND object_id = OBJECT_ID('dbo.HomesExtraPaymentTypes')
)
BEGIN
CREATE UNIQUE INDEX UX_HomesExtraPaymentTypes_Code
    ON dbo.HomesExtraPaymentTypes (Code)
    WHERE IsDeleted = 0;
END;
GO

IF OBJECT_ID('dbo.HomesExtraPaymentPrices', 'U') IS NULL
BEGIN
CREATE TABLE dbo.HomesExtraPaymentPrices
(
    ExtraPaymentPriceId int IDENTITY(1,1) NOT NULL CONSTRAINT PK_HomesExtraPaymentPrices PRIMARY KEY,
    HomesId int NOT NULL,
    SeasonId int NULL,
    StartDate date NOT NULL,
    EndDate date NOT NULL,
    CurrencyId int NULL,
    PriceType nvarchar(32) NULL,
    ExtraPaymentTypeId smallint NOT NULL,
    Value money NOT NULL CONSTRAINT DF_HomesExtraPaymentPrices_Value DEFAULT 0.0,
    Description nvarchar(511) NULL,
    CreatedOn smalldatetime NULL CONSTRAINT DF_HomesExtraPaymentPrices_CreatedOn DEFAULT GETDATE(),
    UpdatedOn smalldatetime NULL,
    IsDeleted bit NOT NULL CONSTRAINT DF_HomesExtraPaymentPrices_IsDeleted DEFAULT 0,
    CONSTRAINT FK_HomesExtraPaymentPrices_Types FOREIGN KEY (ExtraPaymentTypeId)
        REFERENCES dbo.HomesExtraPaymentTypes (ExtraPaymentTypeId)
);
END;
GO

IF NOT EXISTS (SELECT 1 FROM sys.indexes WHERE name = 'IX_HomesExtraPaymentPrices_HomesId' AND object_id = OBJECT_ID('dbo.HomesExtraPaymentPrices'))
CREATE INDEX IX_HomesExtraPaymentPrices_HomesId ON dbo.HomesExtraPaymentPrices (HomesId);
GO

IF NOT EXISTS (SELECT 1 FROM sys.indexes WHERE name = 'IX_HomesExtraPaymentPrices_SeasonId' AND object_id = OBJECT_ID('dbo.HomesExtraPaymentPrices'))
CREATE INDEX IX_HomesExtraPaymentPrices_SeasonId ON dbo.HomesExtraPaymentPrices (SeasonId);
GO

IF NOT EXISTS (SELECT 1 FROM sys.indexes WHERE name = 'IX_HomesExtraPaymentPrices_TypeId' AND object_id = OBJECT_ID('dbo.HomesExtraPaymentPrices'))
CREATE INDEX IX_HomesExtraPaymentPrices_TypeId ON dbo.HomesExtraPaymentPrices (ExtraPaymentTypeId);
GO

IF NOT EXISTS (SELECT 1 FROM sys.indexes WHERE name = 'IX_HomesExtraPaymentPrices_DateRange' AND object_id = OBJECT_ID('dbo.HomesExtraPaymentPrices'))
CREATE INDEX IX_HomesExtraPaymentPrices_DateRange ON dbo.HomesExtraPaymentPrices (StartDate, EndDate);
GO

IF OBJECT_ID(N'[dbo].[HomesExtraPaymentPrices]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[HomesExtraPaymentPrices]', N'CurrencyId') IS NULL
ALTER TABLE dbo.HomesExtraPaymentPrices ADD CurrencyId int NULL;
GO

IF OBJECT_ID(N'[dbo].[HomesExtraPaymentPrices]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[HomesExtraPaymentPrices]', N'PriceType') IS NULL
ALTER TABLE dbo.HomesExtraPaymentPrices ADD PriceType nvarchar(32) NULL;
GO

IF OBJECT_ID(N'[dbo].[HomesExtraPaymentPrices]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[HomesExtraPaymentPrices]', N'Description') IS NULL
ALTER TABLE dbo.HomesExtraPaymentPrices ADD Description nvarchar(511) NULL;
GO

IF OBJECT_ID(N'[dbo].[HomesExtraPaymentPrices]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[HomesExtraPaymentPrices]', N'UpdatedOn') IS NULL
ALTER TABLE dbo.HomesExtraPaymentPrices ADD UpdatedOn smalldatetime NULL;
GO

-- Temizlik gece siniri (Ek Ucretler tarih araligi satirinda; sonradan eklenen sezonlara temizlikGece olarak yazilir)
IF OBJECT_ID(N'[dbo].[HomesExtraPaymentPrices]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[HomesExtraPaymentPrices]', N'ChargeNightLimit') IS NULL
ALTER TABLE dbo.HomesExtraPaymentPrices ADD ChargeNightLimit int NULL;
GO

MERGE dbo.HomesExtraPaymentTypes AS target
USING (VALUES
           (N'hasar', N'Hasar Depozitosu', N'hasar', CONVERT(bit, 0)),
           (N'temizlik', N'Temizlik', N'temizlik', CONVERT(bit, 0)),
           (N'elektrik', N'Elektrik-Su', N'elektrik', CONVERT(bit, 0)),
           (N'isitma', N'Havuz Isıtma', N'isitma', CONVERT(bit, 0))
) AS source (Code, Name, HomeColumnBase, IsIncluded)
ON target.Code = source.Code
WHEN MATCHED THEN
UPDATE SET Name = source.Name, HomeColumnBase = source.HomeColumnBase, IsIncluded = source.IsIncluded, IsDeleted = 0
    WHEN NOT MATCHED THEN
INSERT (Code, Name, HomeColumnBase, IsIncluded)
VALUES (source.Code, source.Name, source.HomeColumnBase, source.IsIncluded);
GO

IF OBJECT_ID(N'[dbo].[Natsisa_Fn_aratarihler2]', N'FN') IS NOT NULL
    DROP FUNCTION [dbo].[Natsisa_Fn_aratarihler2];
GO

CREATE FUNCTION [dbo].[Natsisa_Fn_aratarihler2](
    @tarih1 DATE,
    @tarih2 DATE
)
    RETURNS NVARCHAR(MAX)
AS
BEGIN
    DECLARE @tarihler NVARCHAR(MAX) = '';

    SET @tarih1 = DATEADD(DAY, 1, @tarih1);
    WHILE @tarih1 < @tarih2
BEGIN
            SET @tarihler += (CASE WHEN @tarihler = '' THEN '' ELSE ',' END) +
                             CONCAT(YEAR(@tarih1), '-', FORMAT(@tarih1, 'MM'), '-', FORMAT(@tarih1, 'dd'));
            SET @tarih1 = DATEADD(DAY, 1, @tarih1);
END;

    RETURN @tarihler;
END
GO

IF OBJECT_ID(N'[dbo].[Natsisa_Fn_yenifiyathesapla_tablo]', N'TF') IS NOT NULL
    DROP FUNCTION [dbo].[Natsisa_Fn_yenifiyathesapla_tablo];
GO

CREATE FUNCTION [dbo].[Natsisa_Fn_yenifiyathesapla_tablo](
    @tarih1 DATE,
    @tarih2 DATE,
    @id INT,
    @site INT
)
    RETURNS @result TABLE (
                              ToplamTutar MONEY,
                              IndirimTutari MONEY,
                              SahteIndirimTutari MONEY
                          )
AS
BEGIN
    DECLARE @t1 DATE = @tarih1;
    DECLARE @t2 DATE = @tarih2;
    DECLARE @fyt MONEY = 0;
    DECLARE @sondakika MONEY = 0;
    DECLARE @oran INT = 0;
    DECLARE @fiyatyok INT = 0;
    DECLARE @gece INT = DATEDIFF(DAY, @tarih1, @tarih2);
    DECLARE @indirimToplam MONEY = 0;
    DECLARE @sahteIndirimToplam MONEY = 0;

    WHILE @tarih1 < @tarih2
BEGIN
            DECLARE @fiyat MONEY = 0;
            DECLARE @indirim DECIMAL = 0;
            DECLARE @IndirimTutari MONEY = 0;
            DECLARE @sahte_oran DECIMAL = 0;

SELECT @fiyat = fiyat
FROM sezonlar
WHERE site = @site
  AND LEN(tarih1) >= 8
  AND islem = 'emlak'
  AND islem_id = @id
  AND (@tarih1 BETWEEN CONVERT(DATE, tarih1, 104) AND CONVERT(DATE, tarih2, 104));

SELECT @indirim = ISNULL(oran, 0),
       @sahte_oran = ISNULL(sahte_oran, 0)
FROM indirimler
WHERE site = @site
  AND emlak = @id
  AND @tarih1 BETWEEN tarih1 AND tarih2
  AND CONVERT(DATE, GETDATE()) BETWEEN showDate1 AND showDate2;

SET @fiyat = @fiyat / 7;
            SET @IndirimTutari = (@fiyat / 100) * @indirim;

            SET @indirimToplam += @IndirimTutari;

            IF @sahte_oran > 0
                SET @sahteIndirimToplam += (((@fiyat - @IndirimTutari) * (100 / (100 - @sahte_oran)))) - (@fiyat - @IndirimTutari) + @IndirimTutari;
ELSE
                SET @sahteIndirimToplam += @IndirimTutari;

            SET @fyt += @fiyat - @IndirimTutari;

            SET @tarih1 = DATEADD(DAY, 1, @tarih1);

            IF (@fiyat = 0)
                SET @fiyatyok = 1;
END;

    IF @gece = 5
SELECT @oran = gece_5 FROM genel;
IF @gece = 4
SELECT @oran = gece_4 FROM genel;
IF @gece = 3
SELECT @oran = gece_3 FROM genel;
IF @gece = 2
SELECT @oran = gece_2 FROM genel;
IF @gece = 1
SELECT @oran = gece_1 FROM genel;

SET @fyt += (@fyt / 100) * @oran;

    IF @fiyatyok = 1
        SET @fyt = 0;

SELECT @sondakika = fiyat
FROM sonDakika
WHERE site = @site
  AND islem_id = @id
  AND CONVERT(DATE, tarih1, 104) = @t1
  AND CONVERT(DATE, tarih2, 104) = @t2;

IF @sondakika != 0
        SET @fyt = @sondakika;

INSERT INTO @result (ToplamTutar, IndirimTutari, SahteIndirimTutari)
VALUES (@fyt, @indirimToplam, @sahteIndirimToplam);

RETURN;
END
GO


/* Bakimci kolonlari ve dbo.bakimcilar backfill */
IF OBJECT_ID(N'[dbo].[homes]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[homes]', N'bakimciad') IS NULL
BEGIN
ALTER TABLE [dbo].[homes] ADD [bakimciad] nvarchar(255) NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[homes]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[homes]', N'bakimcitel') IS NULL
BEGIN
ALTER TABLE [dbo].[homes] ADD [bakimcitel] varchar(20) NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[bakimcilar]', N'U') IS NULL
BEGIN
CREATE TABLE [dbo].[bakimcilar]
(
    [id] int IDENTITY(1,1) NOT NULL,
    [homesId] int NULL,
    [bakimciAdi] nvarchar(255) NULL,
    [bakimcitel] varchar(20) NULL,
    [bakimciAdres] nvarchar(500) NULL,
    [bakimciEmail] nvarchar(255) NULL
);
END;
GO

IF OBJECT_ID(N'[dbo].[bakimcilar]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[bakimcilar]', N'id') IS NOT NULL
    AND COLUMNPROPERTY(OBJECT_ID(N'[dbo].[bakimcilar]'), N'id', 'AllowsNull') = 0
    AND NOT EXISTS (
        SELECT 1
        FROM sys.key_constraints
        WHERE [type] = N'PK'
          AND parent_object_id = OBJECT_ID(N'[dbo].[bakimcilar]')
    )
BEGIN
ALTER TABLE [dbo].[bakimcilar]
ADD PRIMARY KEY ([id]);
END;
GO

IF OBJECT_ID(N'[dbo].[bakimcilar]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[bakimcilar]', N'homesId') IS NULL
BEGIN
ALTER TABLE [dbo].[bakimcilar] ADD [homesId] int NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[bakimcilar]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[bakimcilar]', N'bakimciAdi') IS NULL
BEGIN
ALTER TABLE [dbo].[bakimcilar] ADD [bakimciAdi] nvarchar(255) NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[bakimcilar]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[bakimcilar]', N'bakimcitel') IS NULL
BEGIN
ALTER TABLE [dbo].[bakimcilar] ADD [bakimcitel] varchar(20) NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[bakimcilar]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[bakimcilar]', N'bakimciAdres') IS NULL
BEGIN
ALTER TABLE [dbo].[bakimcilar] ADD [bakimciAdres] nvarchar(500) NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[bakimcilar]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[bakimcilar]', N'bakimciEmail') IS NULL
BEGIN
ALTER TABLE [dbo].[bakimcilar] ADD [bakimciEmail] nvarchar(255) NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[bakimcilar]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[bakimcilar]', N'bakimciAdi') IS NOT NULL
BEGIN
DELETE b
FROM [dbo].[bakimcilar] b
CROSS APPLY
(
    SELECT NULLIF(
        LTRIM(RTRIM(REPLACE(REPLACE(REPLACE(REPLACE(CONVERT(nvarchar(255), b.bakimciAdi), N',', N''), N':', N''), N';', N''), N'.', N''))),
        N''
    ) AS cleanName
) c
WHERE NULLIF(REPLACE(REPLACE(c.cleanName, N' ', N''), NCHAR(9), N''), N'') IS NULL
   OR PATINDEX(N'%[A-Za-zÇĞİÖŞÜçğıöşü]%', c.cleanName) = 0;

UPDATE b
SET b.bakimciAdi = c.cleanName
FROM [dbo].[bakimcilar] b
CROSS APPLY
(
    SELECT NULLIF(
        LTRIM(RTRIM(REPLACE(REPLACE(REPLACE(REPLACE(CONVERT(nvarchar(255), b.bakimciAdi), N',', N''), N':', N''), N';', N''), N'.', N''))),
        N''
    ) AS cleanName
) c
WHERE c.cleanName IS NOT NULL
  AND PATINDEX(N'%[A-Za-zÇĞİÖŞÜçğıöşü]%', c.cleanName) > 0
  AND b.bakimciAdi <> c.cleanName;
END;
GO

IF OBJECT_ID(N'[dbo].[bakimcilar]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[bakimcilar]', N'id') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[bakimcilar]', N'bakimcitel') IS NOT NULL
BEGIN
;WITH ExistingBakimci AS
(
    SELECT
        b.id,
        CASE
            WHEN LEFT(p.cleanTel, 4) = '0090' AND LEN(p.cleanTel) = 14 THEN '90' + SUBSTRING(p.cleanTel, 5, 10)
            WHEN LEFT(p.cleanTel, 2) = '90' AND LEN(p.cleanTel) = 12 THEN p.cleanTel
            WHEN LEFT(p.cleanTel, 1) = '0' AND LEN(p.cleanTel) = 11 THEN '90' + SUBSTRING(p.cleanTel, 2, 10)
            WHEN LEN(p.cleanTel) = 10 THEN '90' + p.cleanTel
            ELSE p.cleanTel
        END AS normalizedTel
    FROM [dbo].[bakimcilar] b
    CROSS APPLY
    (
        SELECT NULLIF(
            REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(
                LTRIM(RTRIM(CONVERT(varchar(50), b.bakimcitel))),
                '+', ''), ' ', ''), '(', ''), ')', ''), '-', ''), '.', ''), '/', ''), ',', ''), CHAR(9), ''), CHAR(10), ''), CHAR(13), ''),
            ''
        ) AS cleanTel
    ) p
    WHERE NULLIF(LTRIM(RTRIM(CONVERT(varchar(50), b.bakimcitel))), '') IS NOT NULL
)
UPDATE b
SET b.bakimcitel = LEFT(e.normalizedTel, 20)
FROM [dbo].[bakimcilar] b
INNER JOIN ExistingBakimci e ON e.id = b.id
WHERE b.bakimcitel <> LEFT(e.normalizedTel, 20)
   OR (b.bakimcitel IS NULL AND e.normalizedTel IS NOT NULL)
   OR (b.bakimcitel IS NOT NULL AND e.normalizedTel IS NULL);
END;
GO

IF OBJECT_ID(N'[dbo].[bakimcilar]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[bakimcilar]', N'id') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[bakimcilar]', N'homesId') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[bakimcilar]', N'bakimcitel') IS NOT NULL
BEGIN
;WITH DuplicateBakimci AS
(
    SELECT
        id,
        ROW_NUMBER() OVER (
            PARTITION BY bakimcitel
            ORDER BY
                CASE WHEN homesId IS NULL THEN 1 ELSE 0 END ASC,
                homesId ASC,
                id ASC
        ) AS rn
    FROM [dbo].[bakimcilar]
    WHERE bakimcitel IS NOT NULL
)
DELETE b
FROM [dbo].[bakimcilar] b
INNER JOIN DuplicateBakimci d ON d.id = b.id
WHERE d.rn > 1;
END;
GO

IF OBJECT_ID(N'[dbo].[bakimcilar]', N'U') IS NOT NULL
    AND NOT EXISTS (
        SELECT 1
        FROM sys.indexes
        WHERE name = N'UX_bakimcilar_bakimcitel'
          AND object_id = OBJECT_ID(N'[dbo].[bakimcilar]')
    )
    AND NOT EXISTS (
        SELECT 1
        FROM [dbo].[bakimcilar]
        WHERE [bakimcitel] IS NOT NULL
        GROUP BY [bakimcitel]
        HAVING COUNT(*) > 1
    )
BEGIN
CREATE UNIQUE INDEX [UX_bakimcilar_bakimcitel]
    ON [dbo].[bakimcilar] ([bakimcitel])
    WHERE [bakimcitel] IS NOT NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[homes]', N'U') IS NOT NULL
    AND OBJECT_ID(N'[dbo].[bakimcilar]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[homes]', N'id') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[homes]', N'bakimciad') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[homes]', N'bakimcitel') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[bakimcilar]', N'homesId') IS NOT NULL
BEGIN
;WITH BakimciSource AS
(
    SELECT
        h.id AS homesId,
        n.cleanName AS bakimciAdi,
        LEFT(
            CASE
                WHEN LEFT(p.cleanTel, 4) = '0090' AND LEN(p.cleanTel) = 14 THEN '90' + SUBSTRING(p.cleanTel, 5, 10)
                WHEN LEFT(p.cleanTel, 2) = '90' AND LEN(p.cleanTel) = 12 THEN p.cleanTel
                WHEN LEFT(p.cleanTel, 1) = '0' AND LEN(p.cleanTel) = 11 THEN '90' + SUBSTRING(p.cleanTel, 2, 10)
                WHEN LEN(p.cleanTel) = 10 THEN '90' + p.cleanTel
                ELSE p.cleanTel
            END,
            20
        ) AS bakimcitel,
        ROW_NUMBER() OVER (
            PARTITION BY
                CASE
                    WHEN LEFT(p.cleanTel, 4) = '0090' AND LEN(p.cleanTel) = 14 THEN '90' + SUBSTRING(p.cleanTel, 5, 10)
                    WHEN LEFT(p.cleanTel, 2) = '90' AND LEN(p.cleanTel) = 12 THEN p.cleanTel
                    WHEN LEFT(p.cleanTel, 1) = '0' AND LEN(p.cleanTel) = 11 THEN '90' + SUBSTRING(p.cleanTel, 2, 10)
                    WHEN LEN(p.cleanTel) = 10 THEN '90' + p.cleanTel
                    ELSE p.cleanTel
                END
            ORDER BY h.id ASC
        ) AS rn
    FROM [dbo].[homes] h
    CROSS APPLY
    (
        SELECT NULLIF(
            REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(
                LTRIM(RTRIM(CONVERT(varchar(50), h.bakimcitel))),
                '+', ''), ' ', ''), '(', ''), ')', ''), '-', ''), '.', ''), '/', ''), ',', ''), CHAR(9), ''), CHAR(10), ''), CHAR(13), ''),
            ''
        ) AS cleanTel
    ) p
    CROSS APPLY
    (
        SELECT NULLIF(
            LTRIM(RTRIM(REPLACE(REPLACE(REPLACE(REPLACE(CONVERT(nvarchar(255), h.bakimciad), N',', N''), N':', N''), N';', N''), N'.', N''))),
            N''
        ) AS cleanName
    ) n
    WHERE p.cleanTel IS NOT NULL
      AND PATINDEX('%[0-9]%', p.cleanTel) > 0
      AND NULLIF(REPLACE(REPLACE(n.cleanName, N' ', N''), NCHAR(9), N''), N'') IS NOT NULL
      AND PATINDEX(N'%[A-Za-zÇĞİÖŞÜçğıöşü]%', n.cleanName) > 0
)
MERGE [dbo].[bakimcilar] AS target
USING
(
    SELECT homesId, bakimciAdi, bakimcitel
    FROM BakimciSource
    WHERE rn = 1
) AS source
ON target.bakimcitel = source.bakimcitel
WHEN MATCHED AND (
    target.homesId IS NULL
    OR source.homesId = target.homesId
    OR source.homesId < target.homesId
) THEN
    UPDATE SET
        target.homesId = source.homesId,
        target.bakimciAdi = source.bakimciAdi
WHEN NOT MATCHED BY TARGET THEN
    INSERT (homesId, bakimciAdi, bakimcitel)
    VALUES (source.homesId, source.bakimciAdi, source.bakimcitel);

;WITH HomeCaretaker AS
(
    SELECT
        h.id AS homesId,
        CASE
            WHEN LEFT(p.cleanTel, 4) = '0090' AND LEN(p.cleanTel) = 14 THEN '90' + SUBSTRING(p.cleanTel, 5, 10)
            WHEN LEFT(p.cleanTel, 2) = '90' AND LEN(p.cleanTel) = 12 THEN p.cleanTel
            WHEN LEFT(p.cleanTel, 1) = '0' AND LEN(p.cleanTel) = 11 THEN '90' + SUBSTRING(p.cleanTel, 2, 10)
            WHEN LEN(p.cleanTel) = 10 THEN '90' + p.cleanTel
            ELSE p.cleanTel
        END AS normalizedTel
    FROM [dbo].[homes] h
    CROSS APPLY
    (
        SELECT NULLIF(
            REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(
                LTRIM(RTRIM(CONVERT(varchar(50), h.bakimcitel))),
                '+', ''), ' ', ''), '(', ''), ')', ''), '-', ''), '.', ''), '/', ''), ',', ''), CHAR(9), ''), CHAR(10), ''), CHAR(13), ''),
            ''
        ) AS cleanTel
    ) p
),
RankedBakimci AS
(
    SELECT
        b.id,
        ROW_NUMBER() OVER (
            PARTITION BY b.homesId
            ORDER BY
                CASE WHEN b.bakimcitel = h.normalizedTel THEN 0 ELSE 1 END,
                b.id DESC
        ) AS rn
    FROM [dbo].[bakimcilar] b
    LEFT JOIN HomeCaretaker h ON h.homesId = b.homesId
    WHERE b.homesId IS NOT NULL
)
UPDATE b
SET b.homesId = NULL
FROM [dbo].[bakimcilar] b
INNER JOIN RankedBakimci r ON r.id = b.id
WHERE r.rn > 1;
END;
GO

IF OBJECT_ID(N'[dbo].[TR_homes_bakimcilar_upsert]', N'TR') IS NOT NULL
BEGIN
DROP TRIGGER [dbo].[TR_homes_bakimcilar_upsert];
END;
GO

IF OBJECT_ID(N'[dbo].[homes]', N'U') IS NOT NULL
    AND OBJECT_ID(N'[dbo].[bakimcilar]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[homes]', N'id') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[homes]', N'bakimciad') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[homes]', N'bakimcitel') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[bakimcilar]', N'homesId') IS NOT NULL
BEGIN
EXEC(N'
CREATE TRIGGER [dbo].[TR_homes_bakimcilar_upsert]
ON [dbo].[homes]
AFTER INSERT, UPDATE
AS
BEGIN
    SET NOCOUNT ON;

    IF NOT (UPDATE(bakimciad) OR UPDATE(bakimcitel))
        RETURN;

    ;WITH BakimciSource AS
    (
        SELECT
            i.id AS homesId,
            cn.cleanName AS bakimciAdi,
            LEFT(
                CASE
                    WHEN LEFT(p.cleanTel, 4) = ''0090'' AND LEN(p.cleanTel) = 14 THEN ''90'' + SUBSTRING(p.cleanTel, 5, 10)
                    WHEN LEFT(p.cleanTel, 2) = ''90'' AND LEN(p.cleanTel) = 12 THEN p.cleanTel
                    WHEN LEFT(p.cleanTel, 1) = ''0'' AND LEN(p.cleanTel) = 11 THEN ''90'' + SUBSTRING(p.cleanTel, 2, 10)
                    WHEN LEN(p.cleanTel) = 10 THEN ''90'' + p.cleanTel
                    ELSE p.cleanTel
                END,
                20
            ) AS bakimcitel,
            ROW_NUMBER() OVER (
                PARTITION BY
                    CASE
                        WHEN LEFT(p.cleanTel, 4) = ''0090'' AND LEN(p.cleanTel) = 14 THEN ''90'' + SUBSTRING(p.cleanTel, 5, 10)
                        WHEN LEFT(p.cleanTel, 2) = ''90'' AND LEN(p.cleanTel) = 12 THEN p.cleanTel
                        WHEN LEFT(p.cleanTel, 1) = ''0'' AND LEN(p.cleanTel) = 11 THEN ''90'' + SUBSTRING(p.cleanTel, 2, 10)
                        WHEN LEN(p.cleanTel) = 10 THEN ''90'' + p.cleanTel
                        ELSE p.cleanTel
                    END
                ORDER BY i.id ASC
            ) AS rn
        FROM inserted i
        CROSS APPLY
        (
            SELECT NULLIF(
                REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(
                    LTRIM(RTRIM(CONVERT(varchar(50), i.bakimcitel))),
                    ''+'', ''''), '' '', ''''), ''('', ''''), '')'', ''''), ''-'', ''''), ''.'', ''''), ''/'', ''''), '','', ''''), CHAR(9), ''''), CHAR(10), ''''), CHAR(13), ''''),
                ''''
            ) AS cleanTel
        ) p
        CROSS APPLY
        (
            SELECT NULLIF(
                CASE
                    WHEN LEFT(p.cleanTel, 4) = ''0090'' AND LEN(p.cleanTel) = 14 THEN ''90'' + SUBSTRING(p.cleanTel, 5, 10)
                    WHEN LEFT(p.cleanTel, 2) = ''90'' AND LEN(p.cleanTel) = 12 THEN p.cleanTel
                    WHEN LEFT(p.cleanTel, 1) = ''0'' AND LEN(p.cleanTel) = 11 THEN ''90'' + SUBSTRING(p.cleanTel, 2, 10)
                    WHEN LEN(p.cleanTel) = 10 THEN ''90'' + p.cleanTel
                    ELSE p.cleanTel
                END,
                ''''
            ) AS normalizedTel
        ) n
        CROSS APPLY
        (
            SELECT NULLIF(
                LTRIM(RTRIM(REPLACE(REPLACE(REPLACE(REPLACE(CONVERT(nvarchar(255), i.bakimciad), N'','', N''''), N'':'', N''''), N'';'', N''''), N''.'', N''''))),
                N''''
            ) AS cleanName
        ) cn
        WHERE n.normalizedTel IS NOT NULL
          AND PATINDEX(''%[0-9]%'', n.normalizedTel) > 0
          AND NULLIF(REPLACE(REPLACE(cn.cleanName, N'' '', N''''), NCHAR(9), N''''), N'''') IS NOT NULL
          AND PATINDEX(N''%[A-Za-zÇĞİÖŞÜçğıöşü]%'', cn.cleanName) > 0
    )
    MERGE [dbo].[bakimcilar] WITH (HOLDLOCK) AS target
    USING
    (
        SELECT homesId, bakimciAdi, bakimcitel
        FROM BakimciSource
        WHERE rn = 1
    ) AS source
    ON target.bakimcitel = source.bakimcitel
    WHEN MATCHED AND (
        target.homesId IS NULL
        OR source.homesId = target.homesId
        OR source.homesId < target.homesId
    ) THEN
        UPDATE SET
            target.homesId = source.homesId,
            target.bakimciAdi = source.bakimciAdi
    WHEN NOT MATCHED BY TARGET THEN
        INSERT (homesId, bakimciAdi, bakimcitel)
        VALUES (source.homesId, source.bakimciAdi, source.bakimcitel);

    ;WITH HomeCaretaker AS
    (
        SELECT
            h.id AS homesId,
            CASE
                WHEN LEFT(p.cleanTel, 4) = ''0090'' AND LEN(p.cleanTel) = 14 THEN ''90'' + SUBSTRING(p.cleanTel, 5, 10)
                WHEN LEFT(p.cleanTel, 2) = ''90'' AND LEN(p.cleanTel) = 12 THEN p.cleanTel
                WHEN LEFT(p.cleanTel, 1) = ''0'' AND LEN(p.cleanTel) = 11 THEN ''90'' + SUBSTRING(p.cleanTel, 2, 10)
                WHEN LEN(p.cleanTel) = 10 THEN ''90'' + p.cleanTel
                ELSE p.cleanTel
            END AS normalizedTel
        FROM [dbo].[homes] h
        CROSS APPLY
        (
            SELECT NULLIF(
                REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(
                    LTRIM(RTRIM(CONVERT(varchar(50), h.bakimcitel))),
                    ''+'', ''''), '' '', ''''), ''('', ''''), '')'', ''''), ''-'', ''''), ''.'', ''''), ''/'', ''''), '','', ''''), CHAR(9), ''''), CHAR(10), ''''), CHAR(13), ''''),
                ''''
            ) AS cleanTel
        ) p
    ),
    RankedBakimci AS
    (
        SELECT
            b.id,
            ROW_NUMBER() OVER (
                PARTITION BY b.homesId
                ORDER BY
                    CASE WHEN b.bakimcitel = h.normalizedTel THEN 0 ELSE 1 END,
                    b.id DESC
            ) AS rn
        FROM [dbo].[bakimcilar] b
        LEFT JOIN HomeCaretaker h ON h.homesId = b.homesId
        WHERE b.homesId IS NOT NULL
    )
    UPDATE b
    SET b.homesId = NULL
    FROM [dbo].[bakimcilar] b
    INNER JOIN RankedBakimci r ON r.id = b.id
    WHERE r.rn > 1;
END;
');
END;
GO

IF OBJECT_ID(N'[dbo].[TR_bakimcilar_single_home_assignment]', N'TR') IS NOT NULL
BEGIN
DROP TRIGGER [dbo].[TR_bakimcilar_single_home_assignment];
END;
GO

IF OBJECT_ID(N'[dbo].[bakimcilar]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[bakimcilar]', N'id') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[bakimcilar]', N'homesId') IS NOT NULL
BEGIN
EXEC(N'
CREATE TRIGGER [dbo].[TR_bakimcilar_single_home_assignment]
ON [dbo].[bakimcilar]
AFTER INSERT, UPDATE
AS
BEGIN
    SET NOCOUNT ON;

    IF NOT UPDATE(homesId)
        RETURN;

    ;WITH AffectedHomes AS
    (
        SELECT DISTINCT homesId
        FROM inserted
        WHERE homesId IS NOT NULL
    ),
    RankedBakimci AS
    (
        SELECT
            b.id,
            ROW_NUMBER() OVER (
                PARTITION BY b.homesId
                ORDER BY
                    CASE WHEN i.id IS NOT NULL THEN 0 ELSE 1 END,
                    b.id DESC
            ) AS rn
        FROM [dbo].[bakimcilar] b
        INNER JOIN AffectedHomes h ON h.homesId = b.homesId
        LEFT JOIN inserted i ON i.id = b.id
        WHERE b.homesId IS NOT NULL
    )
    UPDATE b
    SET b.homesId = NULL
    FROM [dbo].[bakimcilar] b
    INNER JOIN RankedBakimci r ON r.id = b.id
    WHERE r.rn > 1;
END;
');
END;
GO


/* Finance semasini olustur */
IF NOT EXISTS
(
    SELECT 1
    FROM sys.schemas
    WHERE name = N'Finance'
)
BEGIN
    EXEC(N'CREATE SCHEMA Finance');
END
GO


/* Currency */
IF OBJECT_ID(N'Finance.Currency', N'U') IS NULL
BEGIN
    CREATE TABLE Finance.Currency
    (
        CurrencyId   TINYINT      NOT NULL
            CONSTRAINT PK_Finance_Currency PRIMARY KEY,
        CurrencyCode NVARCHAR(50) NOT NULL,
        CurrencyName NVARCHAR(20) NULL,
        Symbol       NVARCHAR(3)  NULL,
        SortOrder    TINYINT      NOT NULL
            CONSTRAINT DF_Finance_Currency_SortOrder DEFAULT (0),
        IsDeleted    BIT          NOT NULL
            CONSTRAINT DF_Finance_Currency_IsDeleted DEFAULT (0),
        PosCode      INT          NULL,
        BYID         INT          NULL
    );
END
GO


/* FirstPaymentTypes */
IF OBJECT_ID(N'Finance.FirstPaymentTypes', N'U') IS NULL
BEGIN
    CREATE TABLE Finance.FirstPaymentTypes
    (
        Id    SMALLINT     NULL,
        Title NVARCHAR(50) NULL
    );
END
GO


/* Payments */
IF OBJECT_ID(N'Finance.Payments', N'U') IS NULL
BEGIN
    CREATE TABLE Finance.Payments
    (
        PaymentId INT IDENTITY(1,1) NOT NULL
            CONSTRAINT PK_Finance_Payments PRIMARY KEY,

        CustomerName  NVARCHAR(255) NULL,
        CustomerEmail NVARCHAR(255) NULL,
        CustomerPhone NVARCHAR(50)  NULL,
        ReservationId INT           NULL,

        CreatedOn DATETIME NULL
            CONSTRAINT DF_Finance_Payments_CreatedOn DEFAULT (GETDATE()),

        Ip    NVARCHAR(50) NULL,
        Price DECIMAL(8,2) NOT NULL,

        CurrencyId TINYINT NULL
            CONSTRAINT DF_Finance_Payments_CurrencyId DEFAULT (1)
            CONSTRAINT FK_Finance_Payments_Currency
                REFERENCES Finance.Currency (CurrencyId),

        VirtualPosId  INT          NOT NULL,
        Link          NVARCHAR(50) NULL,
        PaymentStatus INT          NULL,
        Site          INT          NULL,
        ExpiredOn     DATETIME     NULL
    );
END
GO


/* Payments unique index */
IF OBJECT_ID(N'Finance.Payments', N'U') IS NOT NULL
   AND NOT EXISTS
   (
       SELECT 1
       FROM sys.indexes
       WHERE object_id = OBJECT_ID(N'Finance.Payments')
         AND name = N'IX_Finance_Payments_PaymentId_Link'
   )
BEGIN
    CREATE UNIQUE INDEX IX_Finance_Payments_PaymentId_Link
        ON Finance.Payments (PaymentId, Link);
END
GO


/* Rate */
IF OBJECT_ID(N'Finance.Rate', N'U') IS NULL
BEGIN
    CREATE TABLE Finance.Rate
    (
        RateId BIGINT IDENTITY(1,1) NOT NULL
            CONSTRAINT PK_Finance_Rate PRIMARY KEY,

        RateDate       DATE     NOT NULL,
        MainCurrencyId TINYINT  NOT NULL,

        IsDeleted BIT NOT NULL
            CONSTRAINT DF_Finance_Rate_IsDeleted DEFAULT (0),

        CreatedDate SMALLDATETIME NOT NULL
            CONSTRAINT DF_Finance_Rate_CreatedDate DEFAULT (GETDATE()),

        CreatedById  BIGINT        NULL,
        ModifiedDate SMALLDATETIME NULL,
        ModifiedById BIGINT        NULL,
        DeletedDate  SMALLDATETIME NULL,
        DeletedById  BIGINT        NULL
    );
END
GO


/* RateDetail */
IF OBJECT_ID(N'Finance.RateDetail', N'U') IS NULL
BEGIN
    CREATE TABLE Finance.RateDetail
    (
        RateDetailId BIGINT IDENTITY(1,1) NOT NULL
            CONSTRAINT PK_Finance_RateDetail PRIMARY KEY,

        RateId BIGINT NOT NULL,

        FromCurrencyId TINYINT NOT NULL
            CONSTRAINT FK_Finance_RateDetail_FromCurrency
                REFERENCES Finance.Currency (CurrencyId),

        ToCurrencyId TINYINT NOT NULL
            CONSTRAINT FK_Finance_RateDetail_ToCurrency
                REFERENCES Finance.Currency (CurrencyId),

        Buy DECIMAL(18,6) NOT NULL
    );
END
GO


/* RateDetail index */
IF OBJECT_ID(N'Finance.RateDetail', N'U') IS NOT NULL
   AND NOT EXISTS
   (
       SELECT 1
       FROM sys.indexes
       WHERE object_id = OBJECT_ID(N'Finance.RateDetail')
         AND name = N'IX_Finance_RateDetail_RateId_ToCurrencyId'
   )
BEGIN
    CREATE INDEX IX_Finance_RateDetail_RateId_ToCurrencyId
        ON Finance.RateDetail (RateId, ToCurrencyId)
        INCLUDE (FromCurrencyId);
END
GO


/* VirtualPos */
IF OBJECT_ID(N'Finance.VirtualPos', N'U') IS NULL
BEGIN
    CREATE TABLE Finance.VirtualPos
    (
        Id   INT           NOT NULL,
        Name NVARCHAR(100) NULL
    );
END
GO


/* VirtualPosResponses */
IF OBJECT_ID(N'Finance.VirtualPosResponses', N'U') IS NULL
BEGIN
    CREATE TABLE Finance.VirtualPosResponses
    (
        Id INT IDENTITY(1,1) NOT NULL
            CONSTRAINT PK_Finance_VirtualPosResponses PRIMARY KEY,

        VirtualPosId   INT            NULL,
        Response       NVARCHAR(MAX)  NULL,
        CreatedOn      DATETIME       NULL
            CONSTRAINT DF_Finance_VirtualPosResponses_CreatedOn
                DEFAULT (GETDATE()),
        kayitlarId     INT            NULL,
        conversationId NVARCHAR(100)  NULL,
        Data           NVARCHAR(MAX)  NULL,
        PaymentId      INT            NULL
    );
END
GO


/* VirtualPosSettings */
IF OBJECT_ID(N'Finance.VirtualPosSettings', N'U') IS NULL
BEGIN
    CREATE TABLE Finance.VirtualPosSettings
    (
        Name         NVARCHAR(255) NULL,
        Value        NVARCHAR(500) NULL,
        VirtualPosId INT           NULL
    );
END
GO
IF OBJECT_ID(N'[dbo].[defter]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[defter]', N'id') IS NULL
BEGIN
ALTER TABLE [dbo].[defter] ADD [id] int NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[defter]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[defter]', N'rezid') IS NULL
BEGIN
ALTER TABLE [dbo].[defter] ADD [rezid] int NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[destinations]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[destinations]', N'id') IS NULL
BEGIN
ALTER TABLE [dbo].[destinations] ADD [id] int NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[destinations]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[destinations]', N'baslik') IS NULL
BEGIN
ALTER TABLE [dbo].[destinations] ADD [baslik] nvarchar(MAX) NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[destinations]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[destinations]', N'cat') IS NULL
BEGIN
ALTER TABLE [dbo].[destinations] ADD [cat] int NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[dolu]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[dolu]', N'id') IS NULL
BEGIN
ALTER TABLE [dbo].[dolu] ADD [id] int NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[dolu]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[dolu]', N'emlak') IS NULL
BEGIN
ALTER TABLE [dbo].[dolu] ADD [emlak] int NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[dolu]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[dolu]', N'tarih') IS NULL
BEGIN
ALTER TABLE [dbo].[dolu] ADD [tarih] date NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[dolu]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[dolu]', N'tarih2') IS NULL
BEGIN
ALTER TABLE [dbo].[dolu] ADD [tarih2] date NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[dolu]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[dolu]', N'kayitid') IS NULL
BEGIN
ALTER TABLE [dbo].[dolu] ADD [kayitid] int NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[dolu]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[dolu]', N'durum') IS NULL
BEGIN
ALTER TABLE [dbo].[dolu] ADD [durum] int NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[dolu]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[dolu]', N'IsExternal') IS NULL
BEGIN
ALTER TABLE [dbo].[dolu] ADD [IsExternal] bit NULL CONSTRAINT DF_dolu_IsExternal DEFAULT 0;
END;
GO

IF OBJECT_ID(N'[dbo].[dolu_fake]', N'U') IS NULL
BEGIN
CREATE TABLE [dbo].[dolu_fake]
(
    [id] int IDENTITY(1,1) NOT NULL,
    [emlak] int NULL,
    [tarih] date NULL,
    [tarih2] date NULL,
    [durum] int NULL,
    CONSTRAINT [PK_dolu_fake] PRIMARY KEY ([id])
);
END;
GO

IF OBJECT_ID(N'[dbo].[dolu_fake]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[dolu_fake]', N'id') IS NULL
BEGIN
ALTER TABLE [dbo].[dolu_fake] ADD [id] int NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[dolu_fake]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[dolu_fake]', N'emlak') IS NULL
BEGIN
ALTER TABLE [dbo].[dolu_fake] ADD [emlak] int NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[dolu_fake]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[dolu_fake]', N'tarih2') IS NULL
BEGIN
ALTER TABLE [dbo].[dolu_fake] ADD [tarih2] date NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[dolu_fake]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[dolu_fake]', N'tarih') IS NULL
BEGIN
ALTER TABLE [dbo].[dolu_fake] ADD [tarih] date NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[dolu_fake]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[dolu_fake]', N'durum') IS NULL
BEGIN
ALTER TABLE [dbo].[dolu_fake] ADD [durum] int NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[homes]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[homes]', N'id') IS NULL
BEGIN
ALTER TABLE [dbo].[homes] ADD [id] int NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[homes]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[homes]', N'baslik') IS NULL
BEGIN
ALTER TABLE [dbo].[homes] ADD [baslik] nvarchar(MAX) NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[homes]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[homes]', N'emlak_tipi') IS NULL
BEGIN
ALTER TABLE [dbo].[homes] ADD [emlak_tipi] int NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[homes]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[homes]', N'emlak_bolgesi') IS NULL
BEGIN
ALTER TABLE [dbo].[homes] ADD [emlak_bolgesi] int NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[homes]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[homes]', N'n_emlak_bolgesi') IS NULL
BEGIN
ALTER TABLE [dbo].[homes] ADD [n_emlak_bolgesi] int NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[homes]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[homes]', N'url') IS NULL
BEGIN
ALTER TABLE [dbo].[homes] ADD [url] nvarchar(MAX) NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[homes]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[homes]', N'doviz') IS NULL
BEGIN
ALTER TABLE [dbo].[homes] ADD [doviz] nvarchar(255) NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[homes]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[homes]', N'depozito') IS NULL
BEGIN
ALTER TABLE [dbo].[homes] ADD [depozito] nvarchar(255) NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[homes]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[homes]', N'evsahibi') IS NULL
BEGIN
ALTER TABLE [dbo].[homes] ADD [evsahibi] int NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[homes]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[homes]', N'baslik_s3') IS NULL
BEGIN
ALTER TABLE [dbo].[homes] ADD [baslik_s3] nvarchar(MAX) NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[homes]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[homes]', N'kazancorani') IS NULL
BEGIN
ALTER TABLE [dbo].[homes] ADD [kazancorani] int NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[homes]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[homes]', N'rez_takip_yeri_adi') IS NULL
BEGIN
ALTER TABLE [dbo].[homes] ADD [rez_takip_yeri_adi] nvarchar(250) NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[indirimler]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[indirimler]', N'emlak') IS NULL
BEGIN
ALTER TABLE [dbo].[indirimler] ADD [emlak] int NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[indirimler]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[indirimler]', N'tarih1') IS NULL
BEGIN
ALTER TABLE [dbo].[indirimler] ADD [tarih1] date NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[indirimler]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[indirimler]', N'tarih2') IS NULL
BEGIN
ALTER TABLE [dbo].[indirimler] ADD [tarih2] date NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[indirimler]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[indirimler]', N'oran') IS NULL
BEGIN
ALTER TABLE [dbo].[indirimler] ADD [oran] int NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[indirimler]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[indirimler]', N'site') IS NULL
BEGIN
ALTER TABLE [dbo].[indirimler] ADD [site] int NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[indirimler]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[indirimler]', N'showDate1') IS NULL
BEGIN
ALTER TABLE [dbo].[indirimler] ADD [showDate1] date NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[indirimler]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[indirimler]', N'showDate2') IS NULL
BEGIN
ALTER TABLE [dbo].[indirimler] ADD [showDate2] date NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[indirimler]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[indirimler]', N'sahte_oran') IS NULL
BEGIN
ALTER TABLE [dbo].[indirimler] ADD [sahte_oran] int NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[indirimler]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[indirimler]', N'createdDate') IS NULL
BEGIN
ALTER TABLE [dbo].[indirimler] ADD [createdDate] datetime NULL CONSTRAINT DF_indirimler_createdDate DEFAULT GETDATE();
END;
GO

IF OBJECT_ID(N'[dbo].[indirimler]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[indirimler]', N'vitrin') IS NULL
BEGIN
ALTER TABLE [dbo].[indirimler] ADD [vitrin] bit NULL CONSTRAINT DF_indirimler_vitrin DEFAULT 0;
END;
GO

IF OBJECT_ID(N'[dbo].[indirimler]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[indirimler]', N'discountType') IS NULL
BEGIN
ALTER TABLE [dbo].[indirimler] ADD [discountType] int NULL CONSTRAINT DF_indirimler_discountType DEFAULT 1;
END;
GO

IF OBJECT_ID(N'[dbo].[kanun7464]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[kanun7464]', N'homeId') IS NULL
BEGIN
ALTER TABLE [dbo].[kanun7464] ADD [homeId] int NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[kanun7464]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[kanun7464]', N'gavel') IS NULL
BEGIN
ALTER TABLE [dbo].[kanun7464] ADD [gavel] bit NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[kanun7464]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[kanun7464]', N'belgeSuresiTipi') IS NULL
BEGIN
ALTER TABLE [dbo].[kanun7464] ADD [belgeSuresiTipi] int NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[kayitlar]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[kayitlar]', N'id') IS NULL
BEGIN
ALTER TABLE [dbo].[kayitlar] ADD [id] int NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[kayitlar]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[kayitlar]', N'adi') IS NULL
BEGIN
ALTER TABLE [dbo].[kayitlar] ADD [adi] nvarchar(MAX) NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[kayitlar]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[kayitlar]', N'islem_tarihi') IS NULL
BEGIN
ALTER TABLE [dbo].[kayitlar] ADD [islem_tarihi] smalldatetime NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[kayitlar]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[kayitlar]', N'saat') IS NULL
BEGIN
ALTER TABLE [dbo].[kayitlar] ADD [saat] nvarchar(MAX) NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[kayitlar]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[kayitlar]', N'odeme') IS NULL
BEGIN
ALTER TABLE [dbo].[kayitlar] ADD [odeme] int NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[kayitlar]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[kayitlar]', N'musteri') IS NULL
BEGIN
ALTER TABLE [dbo].[kayitlar] ADD [musteri] nvarchar(MAX) NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[kayitlar]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[kayitlar]', N'rez_tarihi') IS NULL
BEGIN
ALTER TABLE [dbo].[kayitlar] ADD [rez_tarihi] date NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[kayitlar]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[kayitlar]', N'gelecek_tarih') IS NULL
BEGIN
ALTER TABLE [dbo].[kayitlar] ADD [gelecek_tarih] date NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[kayitlar]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[kayitlar]', N'toplam_tutar') IS NULL
BEGIN
ALTER TABLE [dbo].[kayitlar] ADD [toplam_tutar] nvarchar(255) NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[kayitlar]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[kayitlar]', N'on_odeme') IS NULL
BEGIN
ALTER TABLE [dbo].[kayitlar] ADD [on_odeme] nvarchar(255) NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[kayitlar]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[kayitlar]', N'kalan') IS NULL
BEGIN
ALTER TABLE [dbo].[kayitlar] ADD [kalan] nvarchar(255) NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[kayitlar]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[kayitlar]', N'temizlik') IS NULL
BEGIN
ALTER TABLE [dbo].[kayitlar] ADD [temizlik] nvarchar(MAX) NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[kayitlar]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[kayitlar]', N'email') IS NULL
BEGIN
ALTER TABLE [dbo].[kayitlar] ADD [email] nvarchar(MAX) NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[kayitlar]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[kayitlar]', N'telefon') IS NULL
BEGIN
ALTER TABLE [dbo].[kayitlar] ADD [telefon] nvarchar(MAX) NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[kayitlar]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[kayitlar]', N'tur') IS NULL
BEGIN
ALTER TABLE [dbo].[kayitlar] ADD [tur] int NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[kayitlar]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[kayitlar]', N'doviz') IS NULL
BEGIN
ALTER TABLE [dbo].[kayitlar] ADD [doviz] nvarchar(50) NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[kayitlar]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[kayitlar]', N'gonderildi') IS NULL
BEGIN
ALTER TABLE [dbo].[kayitlar] ADD [gonderildi] bit NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[kayitlar]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[kayitlar]', N'kur') IS NULL
BEGIN
ALTER TABLE [dbo].[kayitlar] ADD [kur] money NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[kayitlar]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[kayitlar]', N'site') IS NULL
BEGIN
ALTER TABLE [dbo].[kayitlar] ADD [site] int NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[kayitlar]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[kayitlar]', N'evid') IS NULL
BEGIN
ALTER TABLE [dbo].[kayitlar] ADD [evid] int NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[kayitlar]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[kayitlar]', N'satis_kanallari_id') IS NULL
BEGIN
ALTER TABLE [dbo].[kayitlar] ADD [satis_kanallari_id] int NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[kayitlar]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[kayitlar]', N'oznot') IS NULL
BEGIN
ALTER TABLE [dbo].[kayitlar] ADD [oznot] nvarchar(MAX) NULL;
END;
GO

-- Kasa raporu: ev sahibine odendi mi (vv / ovillam panel odemeraporsayfasi). garantivillam panelinde yoktu (05.11).
IF OBJECT_ID(N'[dbo].[kayitlar]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[kayitlar]', N'odendi') IS NULL
BEGIN
ALTER TABLE [dbo].[kayitlar] ADD [odendi] bit NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[kayitlar]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[kayitlar]', N'arandi') IS NULL
BEGIN
ALTER TABLE [dbo].[kayitlar] ADD [arandi] bit NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[kayitlar]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[kayitlar]', N'sozlesme') IS NULL
BEGIN
ALTER TABLE [dbo].[kayitlar] ADD [sozlesme] bit NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[kayitlar]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[kayitlar]', N'promotionCode') IS NULL
BEGIN
ALTER TABLE [dbo].[kayitlar] ADD [promotionCode] nvarchar(20) NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[kayitlar]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[kayitlar]', N'kazancorani') IS NULL
BEGIN
ALTER TABLE [dbo].[kayitlar] ADD [kazancorani] int NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[kayitlar]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[kayitlar]', N'ulkekodu') IS NULL
BEGIN
ALTER TABLE [dbo].[kayitlar] ADD [ulkekodu] int NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[kayitlar]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[kayitlar]', N'kar') IS NULL
BEGIN
ALTER TABLE [dbo].[kayitlar] ADD [kar] nvarchar(50) NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[kayitlar]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[kayitlar]', N'maliyet') IS NULL
BEGIN
ALTER TABLE [dbo].[kayitlar] ADD [maliyet] nvarchar(50) NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[kayitlar]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[kayitlar]', N'btrans_iban') IS NULL
BEGIN
ALTER TABLE [dbo].[kayitlar] ADD [btrans_iban] nvarchar(255) NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[kayitlar]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[kayitlar]', N'btrans_odeme_bilgisi') IS NULL
BEGIN
ALTER TABLE [dbo].[kayitlar] ADD [btrans_odeme_bilgisi] int NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[kayitlar]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[kayitlar]', N'btrans_odeme_yontemi') IS NULL
BEGIN
ALTER TABLE [dbo].[kayitlar] ADD [btrans_odeme_yontemi] int NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[kayitlar]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[kayitlar]', N'iyzico_odeme') IS NULL
BEGIN
ALTER TABLE [dbo].[kayitlar] ADD [iyzico_odeme] bit NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[kayitlar]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[kayitlar]', N'MigrationStatus') IS NULL
BEGIN
ALTER TABLE [dbo].[kayitlar] ADD [MigrationStatus] bit NOT NULL CONSTRAINT [DF_kayitlar_MigrationStatus] DEFAULT 0;
END;
GO

IF OBJECT_ID(N'[dbo].[kisi_bilgileri]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[kisi_bilgileri]', N'id') IS NULL
BEGIN
ALTER TABLE [dbo].[kisi_bilgileri] ADD [id] int NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[kisi_bilgileri]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[kisi_bilgileri]', N'siparis_kodu') IS NULL
BEGIN
ALTER TABLE [dbo].[kisi_bilgileri] ADD [siparis_kodu] int NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[kullanici]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[kullanici]', N'id') IS NULL
BEGIN
ALTER TABLE [dbo].[kullanici] ADD [id] int NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[kullanici]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[kullanici]', N'tel') IS NULL
BEGIN
ALTER TABLE [dbo].[kullanici] ADD [tel] nvarchar(255) NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[kullanici_log_kaydi]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[kullanici_log_kaydi]', N'kullanici_id') IS NULL
BEGIN
ALTER TABLE [dbo].[kullanici_log_kaydi] ADD [kullanici_id] int NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[kullanici_log_kaydi]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[kullanici_log_kaydi]', N'degisiklikler') IS NULL
BEGIN
ALTER TABLE [dbo].[kullanici_log_kaydi] ADD [degisiklikler] nvarchar(max) NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[mesafeler]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[mesafeler]', N'id') IS NULL
BEGIN
ALTER TABLE [dbo].[mesafeler] ADD [id] int NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[mesafeler]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[mesafeler]', N'baslik') IS NULL
BEGIN
ALTER TABLE [dbo].[mesafeler] ADD [baslik] nvarchar(MAX) NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[mesafelerValues]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[mesafelerValues]', N'mesafelerId') IS NULL
BEGIN
ALTER TABLE [dbo].[mesafelerValues] ADD [mesafelerId] int NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[mesafelerValues]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[mesafelerValues]', N'homesId') IS NULL
BEGIN
ALTER TABLE [dbo].[mesafelerValues] ADD [homesId] int NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[odalar]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[odalar]', N'id') IS NULL
BEGIN
ALTER TABLE [dbo].[odalar] ADD [id] int NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[odalarValues]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[odalarValues]', N'homesId') IS NULL
BEGIN
ALTER TABLE [dbo].[odalarValues] ADD [homesId] int NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[odalarValues]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[odalarValues]', N'odalarId') IS NULL
BEGIN
ALTER TABLE [dbo].[odalarValues] ADD [odalarId] int NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[rate]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[rate]', N'CurrencyName') IS NULL
BEGIN
ALTER TABLE [dbo].[rate] ADD [CurrencyName] nvarchar(255) NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[redirects]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[redirects]', N'teklifId') IS NULL
BEGIN
ALTER TABLE [dbo].[redirects] ADD [teklifId] int NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[redirects]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[redirects]', N'expiredDate') IS NULL
BEGIN
ALTER TABLE [dbo].[redirects] ADD [expiredDate] datetime NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[redirects]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[redirects]', N'expiredMode') IS NULL
BEGIN
ALTER TABLE [dbo].[redirects] ADD [expiredMode] int NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[rules]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[rules]', N'id') IS NULL
BEGIN
ALTER TABLE [dbo].[rules] ADD [id] int NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[rulesruletypes]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[rulesruletypes]', N'ruletypes') IS NULL
BEGIN
ALTER TABLE [dbo].[rulesruletypes] ADD [ruletypes] int NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[rulesruletypes]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[rulesruletypes]', N'value') IS NULL
BEGIN
ALTER TABLE [dbo].[rulesruletypes] ADD [value] varchar(500) NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[ruletypes]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[ruletypes]', N'id') IS NULL
BEGIN
ALTER TABLE [dbo].[ruletypes] ADD [id] int NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[satis_kanallari]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[satis_kanallari]', N'id') IS NULL
BEGIN
ALTER TABLE [dbo].[satis_kanallari] ADD [id] int NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[satis_kanallari]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[satis_kanallari]', N'baslik') IS NULL
BEGIN
ALTER TABLE [dbo].[satis_kanallari] ADD [baslik] nvarchar(MAX) NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[sezonlar]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[sezonlar]', N'fiyat') IS NULL
BEGIN
ALTER TABLE [dbo].[sezonlar] ADD [fiyat] int NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[sezonlar]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[sezonlar]', N'tarih1') IS NULL
BEGIN
ALTER TABLE [dbo].[sezonlar] ADD [tarih1] nvarchar(10) NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[sezonlar]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[sezonlar]', N'tarih2') IS NULL
BEGIN
ALTER TABLE [dbo].[sezonlar] ADD [tarih2] nvarchar(10) NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[sezonlar]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[sezonlar]', N'islem') IS NULL
BEGIN
ALTER TABLE [dbo].[sezonlar] ADD [islem] nvarchar(20) NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[sezonlar]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[sezonlar]', N'islem_id') IS NULL
BEGIN
ALTER TABLE [dbo].[sezonlar] ADD [islem_id] int NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[sezonlar]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[sezonlar]', N'site') IS NULL
BEGIN
ALTER TABLE [dbo].[sezonlar] ADD [site] int NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[sites]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[sites]', N'id') IS NULL
BEGIN
ALTER TABLE [dbo].[sites] ADD [id] int NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[sonDakika]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[sonDakika]', N'tarih2') IS NULL
BEGIN
ALTER TABLE [dbo].[sonDakika] ADD [tarih2] nvarchar(MAX) NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[sonDakika]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[sonDakika]', N'islem_id') IS NULL
BEGIN
ALTER TABLE [dbo].[sonDakika] ADD [islem_id] int NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[sonDakika]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[sonDakika]', N'site') IS NULL
BEGIN
ALTER TABLE [dbo].[sonDakika] ADD [site] int NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[teklifler]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[teklifler]', N'id') IS NULL
BEGIN
ALTER TABLE [dbo].[teklifler] ADD [id] int NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[teklifler]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[teklifler]', N'isim') IS NULL
BEGIN
ALTER TABLE [dbo].[teklifler] ADD [isim] nvarchar(50) NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[teklifler]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[teklifler]', N'email') IS NULL
BEGIN
ALTER TABLE [dbo].[teklifler] ADD [email] nvarchar(50) NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[teklifler]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[teklifler]', N'telefon') IS NULL
BEGIN
ALTER TABLE [dbo].[teklifler] ADD [telefon] nvarchar(50) NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[teklifler]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[teklifler]', N'kisi') IS NULL
BEGIN
ALTER TABLE [dbo].[teklifler] ADD [kisi] int NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[teklifler]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[teklifler]', N'parametreler') IS NULL
BEGIN
ALTER TABLE [dbo].[teklifler] ADD [parametreler] nvarchar(MAX) NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[teklifler]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[teklifler]', N'createdOn') IS NULL
BEGIN
ALTER TABLE [dbo].[teklifler] ADD [createdOn] smalldatetime NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[teklifler]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[teklifler]', N'site') IS NULL
BEGIN
ALTER TABLE [dbo].[teklifler] ADD [site] int NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[teklifler]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[teklifler]', N'link') IS NULL
BEGIN
ALTER TABLE [dbo].[teklifler] ADD [link] nvarchar(MAX) NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[tip]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[tip]', N'id') IS NULL
BEGIN
ALTER TABLE [dbo].[tip] ADD [id] int NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[tip]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[tip]', N'cat') IS NULL
BEGIN
ALTER TABLE [dbo].[tip] ADD [cat] int NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[tip]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[tip]', N'aktif') IS NULL
BEGIN
ALTER TABLE [dbo].[tip] ADD [aktif] bit NULL;
END;
GO

IF OBJECT_ID(N'[Finance].[Currency]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[Finance].[Currency]', N'CurrencyId') IS NULL
BEGIN
ALTER TABLE [Finance].[Currency] ADD [CurrencyId] tinyint NULL;
END;
GO

IF OBJECT_ID(N'[Finance].[Currency]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[Finance].[Currency]', N'CurrencyName') IS NULL
BEGIN
ALTER TABLE [Finance].[Currency] ADD [CurrencyName] nvarchar(20) NULL;
END;
GO

IF OBJECT_ID(N'[Finance].[Currency]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[Finance].[Currency]', N'Symbol') IS NULL
BEGIN
ALTER TABLE [Finance].[Currency] ADD [Symbol] nvarchar(3) NULL;
END;
GO

IF OBJECT_ID(N'[Finance].[RateDetail]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[Finance].[RateDetail]', N'RateId') IS NULL
BEGIN
ALTER TABLE [Finance].[RateDetail] ADD [RateId] bigint NULL;
END;
GO

IF OBJECT_ID(N'[Finance].[RateDetail]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[Finance].[RateDetail]', N'FromCurrencyId') IS NULL
BEGIN
ALTER TABLE [Finance].[RateDetail] ADD [FromCurrencyId] tinyint NULL;
END;
GO

IF OBJECT_ID(N'[Finance].[RateDetail]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[Finance].[RateDetail]', N'ToCurrencyId') IS NULL
BEGIN
ALTER TABLE [Finance].[RateDetail] ADD [ToCurrencyId] tinyint NULL;
END;
GO

IF OBJECT_ID(N'[Finance].[RateDetail]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[Finance].[RateDetail]', N'Buy') IS NULL
BEGIN
ALTER TABLE [Finance].[RateDetail] ADD [Buy] decimal(18,6) NULL;
END;
GO

IF OBJECT_ID(N'[KiralamaTakvimi].[CalendarHomes]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[KiralamaTakvimi].[CalendarHomes]', N'homesId') IS NULL
BEGIN
ALTER TABLE [KiralamaTakvimi].[CalendarHomes] ADD [homesId] int NULL;
END;
GO

IF OBJECT_ID(N'[KiralamaTakvimi].[CalendarHomes]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[KiralamaTakvimi].[CalendarHomes]', N'EstateId') IS NULL
BEGIN
ALTER TABLE [KiralamaTakvimi].[CalendarHomes] ADD [EstateId] int NULL;
END;
GO

IF OBJECT_ID(N'[KiralamaTakvimi].[CalendarHomes]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[KiralamaTakvimi].[CalendarHomes]', N'RoomType') IS NULL
BEGIN
ALTER TABLE [KiralamaTakvimi].[CalendarHomes] ADD [RoomType] int NULL;
END;
GO

IF OBJECT_ID(N'[KiralamaTakvimi].[HotelAvailabilityRooms]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[KiralamaTakvimi].[HotelAvailabilityRooms]', N'Date') IS NULL
BEGIN
ALTER TABLE [KiralamaTakvimi].[HotelAvailabilityRooms] ADD [Date] date NULL;
END;
GO

IF OBJECT_ID(N'[KiralamaTakvimi].[HotelAvailabilityRooms]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[KiralamaTakvimi].[HotelAvailabilityRooms]', N'RoomCount') IS NULL
BEGIN
ALTER TABLE [KiralamaTakvimi].[HotelAvailabilityRooms] ADD [RoomCount] int NULL;
END;
GO

IF OBJECT_ID(N'[KiralamaTakvimi].[HotelAvailabilityRooms]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[KiralamaTakvimi].[HotelAvailabilityRooms]', N'EstateId') IS NULL
BEGIN
ALTER TABLE [KiralamaTakvimi].[HotelAvailabilityRooms] ADD [EstateId] int NULL;
END;
GO

IF OBJECT_ID(N'[KiralamaTakvimi].[HotelAvailabilityRooms]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[KiralamaTakvimi].[HotelAvailabilityRooms]', N'IsClosed') IS NULL
BEGIN
ALTER TABLE [KiralamaTakvimi].[HotelAvailabilityRooms] ADD [IsClosed] bit NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[havuztanimlamari]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[havuztanimlamari]', N'id') IS NULL
BEGIN
ALTER TABLE [dbo].[havuztanimlamari] ADD [id] int NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[havuztanimlamari]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[havuztanimlamari]', N'homesId') IS NULL
BEGIN
ALTER TABLE [dbo].[havuztanimlamari] ADD [homesId] int NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[havuztanimlamari]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[havuztanimlamari]', N'tipId') IS NULL
BEGIN
ALTER TABLE [dbo].[havuztanimlamari] ADD [tipId] int NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[havuztanimlamari]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[havuztanimlamari]', N'deger') IS NULL
BEGIN
ALTER TABLE [dbo].[havuztanimlamari] ADD [deger] nvarchar(255) NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[havuztanimlamari]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[havuztanimlamari]', N'havuzTipiId') IS NULL
BEGIN
ALTER TABLE [dbo].[havuztanimlamari] ADD [havuzTipiId] int NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[havuztanimlamari]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[havuztanimlamari]', N'uzunluk') IS NULL
BEGIN
ALTER TABLE [dbo].[havuztanimlamari] ADD [uzunluk] nvarchar(255) NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[havuztanimlamari]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[havuztanimlamari]', N'genislik') IS NULL
BEGIN
ALTER TABLE [dbo].[havuztanimlamari] ADD [genislik] nvarchar(255) NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[havuztanimlamari]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[havuztanimlamari]', N'derinlik') IS NULL
BEGIN
ALTER TABLE [dbo].[havuztanimlamari] ADD [derinlik] nvarchar(255) NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[havuztanimlamari]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[havuztanimlamari]', N'tamKorunakli') IS NULL
BEGIN
ALTER TABLE [dbo].[havuztanimlamari] ADD [tamKorunakli] nvarchar(255) NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[havuztanimlamari]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[havuztanimlamari]', N'isitma') IS NULL
BEGIN
ALTER TABLE [dbo].[havuztanimlamari] ADD [isitma] bit NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[havuztipitanimlari]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[havuztipitanimlari]', N'id') IS NULL
BEGIN
ALTER TABLE [dbo].[havuztipitanimlari] ADD [id] int NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[havuztipitanimlari]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[havuztipitanimlari]', N'baslik') IS NULL
BEGIN
ALTER TABLE [dbo].[havuztipitanimlari] ADD [baslik] nvarchar(100) NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[homes]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[homes]', N'resim') IS NULL
BEGIN
ALTER TABLE [dbo].[homes] ADD [resim] nvarchar(MAX) NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[homes]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[homes]', N'aktif') IS NULL
BEGIN
ALTER TABLE [dbo].[homes] ADD [aktif] bit NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[homes]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[homes]', N'template') IS NULL
BEGIN
ALTER TABLE [dbo].[homes] ADD [template] bit NOT NULL
    CONSTRAINT [DF_homes_template] DEFAULT 0;
END;
GO

IF OBJECT_ID(N'[dbo].[homes]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[homes]', N'hasar') IS NULL
BEGIN
ALTER TABLE [dbo].[homes] ADD [hasar] nvarchar(255) NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[homes]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[homes]', N'kur') IS NULL
BEGIN
ALTER TABLE [dbo].[homes] ADD [kur] money NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[homes]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[homes]', N'sitemap') IS NULL
BEGIN
ALTER TABLE [dbo].[homes] ADD [sitemap] bit NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[HomesExtraPayments]', N'U') IS NULL
BEGIN
CREATE TABLE [dbo].[HomesExtraPayments]
(
    [id] int IDENTITY(1,1) NOT NULL,
    [amount] int NULL,
    [start_date] date NULL,
    [end_date] date NULL,
    [price] int NULL,
    [homesId] int NULL,
    [title] nvarchar(150) NULL,
    [CurrencyId] tinyint NULL,
    [title_s2] nvarchar(150) NULL,
    [Type] tinyint NULL,
    [IsOptional] bit NULL CONSTRAINT [DF_HomesExtraPayments_IsOptional] DEFAULT 1,
    [ChargeNightLimit] int NULL,
    CONSTRAINT [PK_HomesExtraPayments] PRIMARY KEY ([id])
);
END;
GO

IF OBJECT_ID(N'[dbo].[HomesExtraPayments]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[HomesExtraPayments]', N'id') IS NULL
BEGIN
ALTER TABLE [dbo].[HomesExtraPayments] ADD [id] int NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[HomesExtraPayments]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[HomesExtraPayments]', N'amount') IS NULL
BEGIN
ALTER TABLE [dbo].[HomesExtraPayments] ADD [amount] int NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[HomesExtraPayments]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[HomesExtraPayments]', N'start_date') IS NULL
BEGIN
ALTER TABLE [dbo].[HomesExtraPayments] ADD [start_date] date NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[HomesExtraPayments]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[HomesExtraPayments]', N'end_date') IS NULL
BEGIN
ALTER TABLE [dbo].[HomesExtraPayments] ADD [end_date] date NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[HomesExtraPayments]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[HomesExtraPayments]', N'homesId') IS NULL
BEGIN
ALTER TABLE [dbo].[HomesExtraPayments] ADD [homesId] int NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[HomesExtraPayments]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[HomesExtraPayments]', N'title') IS NULL
BEGIN
ALTER TABLE [dbo].[HomesExtraPayments] ADD [title] nvarchar(150) NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[HomesExtraPayments]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[HomesExtraPayments]', N'CurrencyId') IS NULL
BEGIN
ALTER TABLE [dbo].[HomesExtraPayments] ADD [CurrencyId] tinyint NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[HomesExtraPayments]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[HomesExtraPayments]', N'Type') IS NULL
BEGIN
ALTER TABLE [dbo].[HomesExtraPayments] ADD [Type] tinyint NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[HomesExtraPayments]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[HomesExtraPayments]', N'IsOptional') IS NULL
BEGIN
ALTER TABLE [dbo].[HomesExtraPayments] ADD [IsOptional] bit NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[HomesExtraPayments]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[HomesExtraPayments]', N'ChargeNightLimit') IS NULL
BEGIN
ALTER TABLE [dbo].[HomesExtraPayments] ADD [ChargeNightLimit] int NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[promotionCodes]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[promotionCodes]', N'startDate') IS NULL
BEGIN
ALTER TABLE [dbo].[promotionCodes] ADD [startDate] date NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[promotionCodes]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[promotionCodes]', N'endDate') IS NULL
BEGIN
ALTER TABLE [dbo].[promotionCodes] ADD [endDate] date NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[promotionCodes]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[promotionCodes]', N'code') IS NULL
BEGIN
ALTER TABLE [dbo].[promotionCodes] ADD [code] nvarchar(20) NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[promotionCodes]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[promotionCodes]', N'stock') IS NULL
BEGIN
ALTER TABLE [dbo].[promotionCodes] ADD [stock] int NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[promotionCodes]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[promotionCodes]', N'isPrice') IS NULL
BEGIN
ALTER TABLE [dbo].[promotionCodes] ADD [isPrice] bit NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[promotionCodes]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[promotionCodes]', N'value') IS NULL
BEGIN
ALTER TABLE [dbo].[promotionCodes] ADD [value] int NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[sezonlar]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[sezonlar]', N'gece') IS NULL
BEGIN
ALTER TABLE [dbo].[sezonlar] ADD [gece] int NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[sezonlar]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[sezonlar]', N'temizlikgece') IS NULL
BEGIN
ALTER TABLE [dbo].[sezonlar] ADD [temizlikgece] int NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[sezonlar]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[sezonlar]', N'temizlikFiyat') IS NULL
BEGIN
ALTER TABLE [dbo].[sezonlar] ADD [temizlikFiyat] int NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[sezonlar]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[sezonlar]', N'isitmaFiyat') IS NULL
BEGIN
ALTER TABLE [dbo].[sezonlar] ADD [isitmaFiyat] int NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[sezonlar]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[sezonlar]', N'isitmaHizmetDisi') IS NULL
BEGIN
ALTER TABLE [dbo].[sezonlar] ADD [isitmaHizmetDisi] bit NULL;
END;
GO

IF OBJECT_ID(N'[Finance].[Currency]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[Finance].[Currency]', N'CurrencyCode') IS NULL
BEGIN
ALTER TABLE [Finance].[Currency] ADD [CurrencyCode] nvarchar(50) NULL;
END;
GO

IF OBJECT_ID(N'[Finance].[Rate]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[Finance].[Rate]', N'RateId') IS NULL
BEGIN
ALTER TABLE [Finance].[Rate] ADD [RateId] bigint NULL;
END;
GO

IF OBJECT_ID(N'[KiralamaTakvimi].[CalendarHomes]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[KiralamaTakvimi].[CalendarHomes]', N'BookableDirectly') IS NULL
BEGIN
ALTER TABLE [KiralamaTakvimi].[CalendarHomes] ADD [BookableDirectly] bit NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[kayitlar]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[kayitlar]', N'onaylanmaTarihi2') IS NULL
BEGIN
ALTER TABLE [dbo].[kayitlar] ADD [onaylanmaTarihi2] date NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[blockList]', N'U') IS NULL
BEGIN
CREATE TABLE [dbo].[blockList]
(
    [id]           int IDENTITY(1,1) NOT NULL
    CONSTRAINT [PK_blockList] PRIMARY KEY,
    [ip]           nvarchar(200) NULL,
    [minute]       int NULL,
    [createdDate]  datetime NULL
    CONSTRAINT [DF_blockList_createdDate] DEFAULT GETDATE(),
    [modifiedDate] datetime NULL
    CONSTRAINT [DF_blockList_modifiedDate] DEFAULT GETDATE()
    );
END;
GO

IF OBJECT_ID(N'[dbo].[GuestWelcomeMessages]', N'U') IS NULL
BEGIN
CREATE TABLE [dbo].[GuestWelcomeMessages]
(
    [rezid] int NOT NULL,
    [HosgeldinMesaji] nvarchar(MAX) NOT NULL
    CONSTRAINT [DF_GuestWelcomeMessages_HosgeldinMesaji] DEFAULT N'Hoşgeldin Mesajı'
    );
END;
GO

IF OBJECT_ID(N'[dbo].[GuestWelcomeMessages]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[GuestWelcomeMessages]', N'rezid') IS NULL
BEGIN
ALTER TABLE [dbo].[GuestWelcomeMessages] ADD [rezid] int NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[GuestWelcomeMessages]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[GuestWelcomeMessages]', N'HosgeldinMesaji') IS NULL
BEGIN
ALTER TABLE [dbo].[GuestWelcomeMessages] ADD [HosgeldinMesaji] nvarchar(MAX) NOT NULL
    CONSTRAINT [DF_GuestWelcomeMessages_HosgeldinMesaji_Add] DEFAULT N'Hoşgeldin Mesajı';
END;
GO

IF OBJECT_ID(N'[dbo].[GuestWelcomeMessages]', N'U') IS NOT NULL
    AND NOT EXISTS (
        SELECT 1
        FROM sys.indexes
        WHERE name = N'UX_GuestWelcomeMessages_rezid'
          AND object_id = OBJECT_ID(N'[dbo].[GuestWelcomeMessages]')
    )
BEGIN
CREATE UNIQUE INDEX [UX_GuestWelcomeMessages_rezid]
    ON [dbo].[GuestWelcomeMessages] ([rezid])
    WHERE [rezid] IS NOT NULL;
END;
GO

IF OBJECT_ID('dbo.HomesExtraPaymentTypes', 'U') IS NULL
BEGIN
CREATE TABLE dbo.HomesExtraPaymentTypes
(
    ExtraPaymentTypeId smallint IDENTITY(1,1) NOT NULL CONSTRAINT PK_HomesExtraPaymentTypes PRIMARY KEY,
    Code nvarchar(64) NOT NULL,
    Name nvarchar(255) NOT NULL,
    HomeColumnBase nvarchar(64) NOT NULL,
    IsDeleted bit NOT NULL CONSTRAINT DF_HomesExtraPaymentTypes_IsDeleted DEFAULT 0,
    IsIncluded bit NOT NULL CONSTRAINT DF_HomesExtraPaymentTypes_IsIncluded DEFAULT 0
);
END;
GO

IF NOT EXISTS (
    SELECT 1
    FROM sys.indexes
    WHERE name = 'UX_HomesExtraPaymentTypes_Code'
      AND object_id = OBJECT_ID('dbo.HomesExtraPaymentTypes')
)
BEGIN
CREATE UNIQUE INDEX UX_HomesExtraPaymentTypes_Code
    ON dbo.HomesExtraPaymentTypes (Code)
    WHERE IsDeleted = 0;
END;
GO

IF OBJECT_ID('dbo.HomesExtraPaymentPrices', 'U') IS NULL
BEGIN
CREATE TABLE dbo.HomesExtraPaymentPrices
(
    ExtraPaymentPriceId int IDENTITY(1,1) NOT NULL CONSTRAINT PK_HomesExtraPaymentPrices PRIMARY KEY,
    HomesId int NOT NULL,
    SeasonId int NULL,
    StartDate date NOT NULL,
    EndDate date NOT NULL,
    CurrencyId int NULL,
    PriceType nvarchar(32) NULL,
    ExtraPaymentTypeId smallint NOT NULL,
    Value money NOT NULL CONSTRAINT DF_HomesExtraPaymentPrices_Value DEFAULT 0.0,
    Description nvarchar(511) NULL,
    CreatedOn smalldatetime NULL CONSTRAINT DF_HomesExtraPaymentPrices_CreatedOn DEFAULT GETDATE(),
    UpdatedOn smalldatetime NULL,
    IsDeleted bit NOT NULL CONSTRAINT DF_HomesExtraPaymentPrices_IsDeleted DEFAULT 0,
    CONSTRAINT FK_HomesExtraPaymentPrices_Types FOREIGN KEY (ExtraPaymentTypeId)
        REFERENCES dbo.HomesExtraPaymentTypes (ExtraPaymentTypeId)
);
END;
GO

IF NOT EXISTS (SELECT 1 FROM sys.indexes WHERE name = 'IX_HomesExtraPaymentPrices_HomesId' AND object_id = OBJECT_ID('dbo.HomesExtraPaymentPrices'))
CREATE INDEX IX_HomesExtraPaymentPrices_HomesId ON dbo.HomesExtraPaymentPrices (HomesId);
GO

IF NOT EXISTS (SELECT 1 FROM sys.indexes WHERE name = 'IX_HomesExtraPaymentPrices_SeasonId' AND object_id = OBJECT_ID('dbo.HomesExtraPaymentPrices'))
CREATE INDEX IX_HomesExtraPaymentPrices_SeasonId ON dbo.HomesExtraPaymentPrices (SeasonId);
GO

IF NOT EXISTS (SELECT 1 FROM sys.indexes WHERE name = 'IX_HomesExtraPaymentPrices_TypeId' AND object_id = OBJECT_ID('dbo.HomesExtraPaymentPrices'))
CREATE INDEX IX_HomesExtraPaymentPrices_TypeId ON dbo.HomesExtraPaymentPrices (ExtraPaymentTypeId);
GO

IF NOT EXISTS (SELECT 1 FROM sys.indexes WHERE name = 'IX_HomesExtraPaymentPrices_DateRange' AND object_id = OBJECT_ID('dbo.HomesExtraPaymentPrices'))
CREATE INDEX IX_HomesExtraPaymentPrices_DateRange ON dbo.HomesExtraPaymentPrices (StartDate, EndDate);
GO

IF OBJECT_ID(N'[dbo].[HomesExtraPaymentPrices]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[HomesExtraPaymentPrices]', N'CurrencyId') IS NULL
ALTER TABLE dbo.HomesExtraPaymentPrices ADD CurrencyId int NULL;
GO

IF OBJECT_ID(N'[dbo].[HomesExtraPaymentPrices]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[HomesExtraPaymentPrices]', N'PriceType') IS NULL
ALTER TABLE dbo.HomesExtraPaymentPrices ADD PriceType nvarchar(32) NULL;
GO

IF OBJECT_ID(N'[dbo].[HomesExtraPaymentPrices]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[HomesExtraPaymentPrices]', N'Description') IS NULL
ALTER TABLE dbo.HomesExtraPaymentPrices ADD Description nvarchar(511) NULL;
GO

IF OBJECT_ID(N'[dbo].[HomesExtraPaymentPrices]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[HomesExtraPaymentPrices]', N'UpdatedOn') IS NULL
ALTER TABLE dbo.HomesExtraPaymentPrices ADD UpdatedOn smalldatetime NULL;
GO

-- Temizlik gece siniri (Ek Ucretler tarih araligi satirinda; sonradan eklenen sezonlara temizlikGece olarak yazilir)
IF OBJECT_ID(N'[dbo].[HomesExtraPaymentPrices]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[HomesExtraPaymentPrices]', N'ChargeNightLimit') IS NULL
ALTER TABLE dbo.HomesExtraPaymentPrices ADD ChargeNightLimit int NULL;
GO

MERGE dbo.HomesExtraPaymentTypes AS target
USING (VALUES
           (N'hasar', N'Hasar Depozitosu', N'hasar', CONVERT(bit, 0)),
           (N'temizlik', N'Temizlik', N'temizlik', CONVERT(bit, 0)),
           (N'elektrik', N'Elektrik-Su', N'elektrik', CONVERT(bit, 0)),
           (N'isitma', N'Havuz Isıtma', N'isitma', CONVERT(bit, 0))
) AS source (Code, Name, HomeColumnBase, IsIncluded)
ON target.Code = source.Code
WHEN MATCHED THEN
UPDATE SET Name = source.Name, HomeColumnBase = source.HomeColumnBase, IsIncluded = source.IsIncluded, IsDeleted = 0
    WHEN NOT MATCHED THEN
INSERT (Code, Name, HomeColumnBase, IsIncluded)
VALUES (source.Code, source.Name, source.HomeColumnBase, source.IsIncluded);
GO

IF OBJECT_ID(N'[dbo].[Natsisa_Fn_aratarihler2]', N'FN') IS NOT NULL
    DROP FUNCTION [dbo].[Natsisa_Fn_aratarihler2];
GO

CREATE FUNCTION [dbo].[Natsisa_Fn_aratarihler2](
    @tarih1 DATE,
    @tarih2 DATE
)
    RETURNS NVARCHAR(MAX)
AS
BEGIN
    DECLARE @tarihler NVARCHAR(MAX) = '';

    SET @tarih1 = DATEADD(DAY, 1, @tarih1);
    WHILE @tarih1 < @tarih2
BEGIN
            SET @tarihler += (CASE WHEN @tarihler = '' THEN '' ELSE ',' END) +
                             CONCAT(YEAR(@tarih1), '-', FORMAT(@tarih1, 'MM'), '-', FORMAT(@tarih1, 'dd'));
            SET @tarih1 = DATEADD(DAY, 1, @tarih1);
END;

    RETURN @tarihler;
END
GO

IF OBJECT_ID(N'[dbo].[Natsisa_Fn_yenifiyathesapla_tablo]', N'TF') IS NOT NULL
    DROP FUNCTION [dbo].[Natsisa_Fn_yenifiyathesapla_tablo];
GO

CREATE FUNCTION [dbo].[Natsisa_Fn_yenifiyathesapla_tablo](
    @tarih1 DATE,
    @tarih2 DATE,
    @id INT,
    @site INT
)
    RETURNS @result TABLE (
                              ToplamTutar MONEY,
                              IndirimTutari MONEY,
                              SahteIndirimTutari MONEY
                          )
AS
BEGIN
    DECLARE @t1 DATE = @tarih1;
    DECLARE @t2 DATE = @tarih2;
    DECLARE @fyt MONEY = 0;
    DECLARE @sondakika MONEY = 0;
    DECLARE @oran INT = 0;
    DECLARE @fiyatyok INT = 0;
    DECLARE @gece INT = DATEDIFF(DAY, @tarih1, @tarih2);
    DECLARE @indirimToplam MONEY = 0;
    DECLARE @sahteIndirimToplam MONEY = 0;

    WHILE @tarih1 < @tarih2
BEGIN
            DECLARE @fiyat MONEY = 0;
            DECLARE @indirim DECIMAL = 0;
            DECLARE @IndirimTutari MONEY = 0;
            DECLARE @sahte_oran DECIMAL = 0;

SELECT @fiyat = fiyat
FROM sezonlar
WHERE site = @site
  AND LEN(tarih1) >= 8
  AND islem = 'emlak'
  AND islem_id = @id
  AND (@tarih1 BETWEEN CONVERT(DATE, tarih1, 104) AND CONVERT(DATE, tarih2, 104));

SELECT @indirim = ISNULL(oran, 0),
       @sahte_oran = ISNULL(sahte_oran, 0)
FROM indirimler
WHERE site = @site
  AND emlak = @id
  AND @tarih1 BETWEEN tarih1 AND tarih2
  AND CONVERT(DATE, GETDATE()) BETWEEN showDate1 AND showDate2;

SET @fiyat = @fiyat / 7;
            SET @IndirimTutari = (@fiyat / 100) * @indirim;

            SET @indirimToplam += @IndirimTutari;

            IF @sahte_oran > 0
                SET @sahteIndirimToplam += (((@fiyat - @IndirimTutari) * (100 / (100 - @sahte_oran)))) - (@fiyat - @IndirimTutari) + @IndirimTutari;
ELSE
                SET @sahteIndirimToplam += @IndirimTutari;

            SET @fyt += @fiyat - @IndirimTutari;

            SET @tarih1 = DATEADD(DAY, 1, @tarih1);

            IF (@fiyat = 0)
                SET @fiyatyok = 1;
END;

    IF @gece = 5
SELECT @oran = gece_5 FROM genel;
IF @gece = 4
SELECT @oran = gece_4 FROM genel;
IF @gece = 3
SELECT @oran = gece_3 FROM genel;
IF @gece = 2
SELECT @oran = gece_2 FROM genel;
IF @gece = 1
SELECT @oran = gece_1 FROM genel;

SET @fyt += (@fyt / 100) * @oran;

    IF @fiyatyok = 1
        SET @fyt = 0;

SELECT @sondakika = fiyat
FROM sonDakika
WHERE site = @site
  AND islem_id = @id
  AND CONVERT(DATE, tarih1, 104) = @t1
  AND CONVERT(DATE, tarih2, 104) = @t2;

IF @sondakika != 0
        SET @fyt = @sondakika;

INSERT INTO @result (ToplamTutar, IndirimTutari, SahteIndirimTutari)
VALUES (@fyt, @indirimToplam, @sahteIndirimToplam);

RETURN;
END
GO

IF OBJECT_ID(N'[dbo].[sites]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[sites]', N'natsisa_color') IS NULL
BEGIN
ALTER TABLE [dbo].[sites] ADD [natsisa_color] nvarchar(20) NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[kayitlar]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[kayitlar]', N'onOdemeOrani') IS NULL
BEGIN
ALTER TABLE [dbo].[kayitlar] ADD [onOdemeOrani] decimal(9,4) NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[kayitlar]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[kayitlar]', N'gorevliKullaniciId') IS NULL
BEGIN
ALTER TABLE [dbo].[kayitlar] ADD [gorevliKullaniciId] bigint NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[kayitlar]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[kayitlar]', N'gorevliKullaniciAdi') IS NULL
BEGIN
ALTER TABLE [dbo].[kayitlar] ADD [gorevliKullaniciAdi] nvarchar(100) NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[kayitlar_odeme]', N'U') IS NULL
BEGIN
CREATE TABLE [dbo].[kayitlar_odeme](
	[kayitid] [int] NOT NULL,
	[satis_bedeli] [money] NULL,
	[indirim_site] [money] NULL,
	[indirim_evsahibi] [money] NULL,
	[toplam_tutar] [money] NULL,
	[on_odeme] [money] NULL,
	[kalan] [money] NULL,
	[ekstra_ucretler] [money] NULL,
	[kazanc_tutari] [money] NULL,
	[evsahibi_kazanc_tutari] [money] NULL,
	[evsahibi_kalan] [money] NULL,
	[doviz] [nvarchar](10) NULL,
	[kur] [money] NULL,
	[createdDate] [datetime] NULL,
	[modifedDate] [datetime] NULL,
 CONSTRAINT [PK_kayitlar_odeme] PRIMARY KEY CLUSTERED 
(
	[kayitid] ASC
)WITH (PAD_INDEX = OFF, STATISTICS_NORECOMPUTE = OFF, IGNORE_DUP_KEY = OFF, ALLOW_ROW_LOCKS = ON, ALLOW_PAGE_LOCKS = ON, OPTIMIZE_FOR_SEQUENTIAL_KEY = OFF) ON [PRIMARY]
) ON [PRIMARY];

ALTER TABLE [dbo].[kayitlar_odeme] ADD  CONSTRAINT [DF_kayitlar_odeme_satis_bedeli]  DEFAULT ((0)) FOR [satis_bedeli];
ALTER TABLE [dbo].[kayitlar_odeme] ADD  CONSTRAINT [DF_kayitlar_odeme_indirim_site]  DEFAULT ((0)) FOR [indirim_site];
ALTER TABLE [dbo].[kayitlar_odeme] ADD  CONSTRAINT [DF_kayitlar_odeme_indirim]  DEFAULT ((0)) FOR [indirim_evsahibi];
ALTER TABLE [dbo].[kayitlar_odeme] ADD  CONSTRAINT [DF_kayitlar_odeme_toplam_tutar]  DEFAULT ((0)) FOR [toplam_tutar];
ALTER TABLE [dbo].[kayitlar_odeme] ADD  CONSTRAINT [DF_kayitlar_odeme_on_odeme]  DEFAULT ((0)) FOR [on_odeme];
ALTER TABLE [dbo].[kayitlar_odeme] ADD  CONSTRAINT [DF_kayitlar_odeme_kalan]  DEFAULT ((0)) FOR [kalan];
ALTER TABLE [dbo].[kayitlar_odeme] ADD  CONSTRAINT [DF_kayitlar_odeme_ekstra_ucretler]  DEFAULT ((0)) FOR [ekstra_ucretler];
ALTER TABLE [dbo].[kayitlar_odeme] ADD  CONSTRAINT [DF_kayitlar_odeme_kazanc_tutari]  DEFAULT ((0)) FOR [kazanc_tutari];
ALTER TABLE [dbo].[kayitlar_odeme] ADD  CONSTRAINT [DF_kayitlar_odeme_evsahibi_kazanc_tutari]  DEFAULT ((0)) FOR [evsahibi_kazanc_tutari];
ALTER TABLE [dbo].[kayitlar_odeme] ADD  CONSTRAINT [DF_kayitlar_odeme_evsahibi_kalan]  DEFAULT ((0)) FOR [evsahibi_kalan];
ALTER TABLE [dbo].[kayitlar_odeme] ADD  CONSTRAINT [DF_kayitlar_odeme_doviz]  DEFAULT (N'tl') FOR [doviz];
ALTER TABLE [dbo].[kayitlar_odeme] ADD  CONSTRAINT [DF_kayitlar_odeme_kur]  DEFAULT ((1)) FOR [kur];
ALTER TABLE [dbo].[kayitlar_odeme] ADD  CONSTRAINT [DF_kayitlar_odeme_createdDate]  DEFAULT (getdate()) FOR [createdDate];
END;
GO

IF OBJECT_ID(N'[dbo].[fnTemizle]', N'FN') IS NULL
BEGIN
    EXEC(N'
    CREATE FUNCTION [dbo].[fnTemizle](@val nvarchar(MAX))
    RETURNS nvarchar(MAX)
    AS
    BEGIN
        IF @val IS NULL RETURN NULL;
        DECLARE @clean nvarchar(MAX) = LTRIM(RTRIM(@val));
        SET @clean = REPLACE(@clean, N'' ₺'', N'''');
        SET @clean = REPLACE(@clean, N''TL'', N'''');
        SET @clean = REPLACE(@clean, N''EUR'', N'''');
        SET @clean = REPLACE(@clean, N''USD'', N'''');
        SET @clean = REPLACE(@clean, N''GBP'', N'''');
        SET @clean = REPLACE(@clean, N''€'', N'''');
        SET @clean = REPLACE(@clean, N''$'', N'''');
        SET @clean = REPLACE(@clean, N''£'', N'''');
        RETURN @clean;
    END;
    ');
END;
GO

IF OBJECT_ID(N'[dbo].[kayitlar]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[kayitlar]', N'eskifiyat') IS NULL
BEGIN
    ALTER TABLE [dbo].[kayitlar] ADD [eskifiyat] nvarchar(50) NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[kayitlar]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[kayitlar]', N'indirimevsahibi') IS NULL
BEGIN
    ALTER TABLE [dbo].[kayitlar] ADD [indirimevsahibi] bit NULL;
END;
GO

-- Rezervasyon indirimini kim karsiladi (ortak model, natsisa docs/devir/ortak-model.md): iki tutar.
-- ovillam'da zaten var (panel + site yazar). Diger sitelerde Natsisa yazar; panel bilmez, tutarAktar tutarlari ancak
-- toplamlari gercek indirime esitse kullanir (panelden fiyat degisirse indirimevsahibi bayragina doner).
-- Varsayilan yok: mevcut kayitlar NULL kalir, hesap degismez.
IF OBJECT_ID(N'[dbo].[kayitlar]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[kayitlar]', N'sitesahibi_indirimi') IS NULL
BEGIN
    ALTER TABLE [dbo].[kayitlar] ADD [sitesahibi_indirimi] money NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[kayitlar]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[kayitlar]', N'evsahibi_indirimi') IS NULL
BEGIN
    ALTER TABLE [dbo].[kayitlar] ADD [evsahibi_indirimi] money NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[kayitlar]', N'U') IS NOT NULL
    AND OBJECT_ID(N'[dbo].[kayitlar_odeme]', N'U') IS NOT NULL
BEGIN
    IF OBJECT_ID(N'[dbo].[tutarAktar]', N'TR') IS NOT NULL
        DROP TRIGGER [dbo].[tutarAktar];

    DECLARE @tsql nvarchar(max) = N'
    CREATE TRIGGER [dbo].[tutarAktar] 
    ON [dbo].[kayitlar]
    AFTER INSERT,UPDATE AS
    BEGIN

        DECLARE @satisbedeli nvarchar(20); /* eskifiyat */
        DECLARE @indirime_evsahibi bit; /* indirimevsahibi */
        DECLARE @toplamtutar nvarchar(20);
        DECLARE @onodeme nvarchar(20);
        DECLARE @kalan nvarchar(20);
        DECLARE @temizlik nvarchar(20);
        DECLARE @elektrik nvarchar(20);
        DECLARE @isitma nvarchar(20);
        DECLARE @kayitlarKar nvarchar(20);
        DECLARE @odeme_turu int; /* tur */
        DECLARE @doviz nvarchar(10);
        DECLARE @kur money;
        DECLARE @kayitid int;
        DECLARE @ekstraUcretler money;
        DECLARE @kazancTutari money;
        DECLARE @evsahibiKazanc money;
        DECLARE @kazancorani int;
        DECLARE @indirim money;
        DECLARE @evsahibiKalan money;
        /* Ortak model: indirim kim karsiladi. Oncelik: ayrik tutarlar (toplami indirime esitse) > indirimevsahibi */
        DECLARE @splitSite nvarchar(50);    /* sitesahibi_indirimi (kolon yoksa NULL) */
        DECLARE @splitOwner nvarchar(50);   /* evsahibi_indirimi */
        DECLARE @splitHakedis nvarchar(50); /* evsahibi_hakedis = firma hakedisi (ovillam) */
        DECLARE @indirimSite money;
        DECLARE @indirimEvsahibi money;

        select top 1 
            @satisbedeli                    = dbo.fnTemizle((case when isnull(nullif(ltrim(rtrim(eskifiyat)),''''),''0'')=''0'' then toplam_tutar else eskifiyat end)),
            @indirime_evsahibi              = isnull(indirimevsahibi,0),
            @toplamtutar                    = dbo.fnTemizle(toplam_tutar),
            @onodeme                        = dbo.fnTemizle(on_odeme),
            @kalan                          = dbo.fnTemizle(kalan),
            @temizlik                       = dbo.fnTemizle(temizlik),
            @elektrik                       = dbo.fnTemizle(elektrik),
            @isitma                         = '''',
            @odeme_turu                     = tur,
            @doviz                          = isnull(doviz,''tl''),
            @kur                            = (case when isnull(doviz,''tl'')=''tl'' then 1 else isnull(kur,1) end),
            @kayitid                        = id,
            @kazancorani                    = isnull(TRY_CONVERT(int, kazancorani),0),
            @kayitlarKar                    = dbo.fnTemizle(kar),
            @splitSite                      = {{SPLIT_SITE}},
            @splitOwner                     = {{SPLIT_OWNER}},
            @splitHakedis                   = {{SPLIT_HAKEDIS}}
        from inserted i;

        if @kayitid is not null 
        begin
            if @odeme_turu=2 
            begin
                SET @onodeme                    = @toplamtutar;
                SET @kalan                      = 0;
            end;
        
            /* küsüratlar nokta ile ayrılmadıysa noktaları siler */
            select @satisbedeli                 = replace(@satisbedeli,(case when NOT MIN(LEN(value))>2 then '''' else ''.'' end),'''') from string_split(@satisbedeli,''.'');
            select @toplamtutar                 = replace(@toplamtutar,(case when NOT MIN(LEN(value))>2 then '''' else ''.'' end),'''') from string_split(@toplamtutar,''.'');
            select @onodeme                     = replace(@onodeme,(case when NOT MIN(LEN(value))>2 then '''' else ''.'' end),'''') from string_split(@onodeme,''.'');
            select @kalan                       = replace(@kalan,(case when NOT MIN(LEN(value))>2 then '''' else ''.'' end),'''') from string_split(@kalan,''.'');
            select @temizlik                    = replace(@temizlik,(case when NOT MIN(LEN(value))>2 then '''' else ''.'' end),'''') from string_split(@temizlik,''.'');
            select @elektrik                    = replace(@elektrik,(case when NOT MIN(LEN(value))>2 then '''' else ''.'' end),'''') from string_split(@elektrik,''.'');
            select @isitma                      = replace(@isitma,(case when NOT MIN(LEN(value))>2 then '''' else ''.'' end),'''') from string_split(@isitma,''.'');

            /* küsüratlar virgül ile ayrılmadıysa virgül siler */							  
            select @satisbedeli                 = replace(@satisbedeli,(case when MIN(LEN(value))>2 then '''' else '','' end),'''') from string_split(@satisbedeli,'','');
            select @toplamtutar                 = replace(@toplamtutar,(case when MIN(LEN(value))>2 then '''' else '','' end),'''') from string_split(@toplamtutar,'','');
            select @onodeme                     = replace(@onodeme,(case when MIN(LEN(value))>2 then '''' else '','' end),'''') from string_split(@onodeme,'','');
            select @kalan                       = replace(@kalan,(case when MIN(LEN(value))>2 then '''' else '','' end),'''') from string_split(@kalan,'','');
            select @temizlik                    = replace(@temizlik,(case when MIN(LEN(value))>2 then '''' else '','' end),'''') from string_split(@temizlik,'','');
            select @elektrik                    = replace(@elektrik,(case when MIN(LEN(value))>2 then '''' else '','' end),'''') from string_split(@elektrik,'','');
            select @isitma                      = replace(@isitma,(case when MIN(LEN(value))>2 then '''' else '','' end),'''') from string_split(@isitma,'','');
                              
            /* küsüratlar virgül ile girildiyse nokta ile değiştirir ve money formatına çevirir. */	
            DECLARE @NEWsatisbedeli money       = cast(isnull(replace(@satisbedeli,'','',''.''),0) as money);
            DECLARE @NEWtoplamtutar money       = cast(isnull(replace(@toplamtutar,'','',''.''),0) as money);
            DECLARE @NEWonodeme money           = cast(isnull(replace(@onodeme,'','',''.''),0) as money);
            DECLARE @NEWkalan money             = cast(isnull(replace(@kalan,'','',''.''),0) as money);
        
            SET @temizlik                       = isnull(replace(@temizlik,'','',''.''),0);
            SET @elektrik                       = isnull(replace(@elektrik,'','',''.''),0);
            SET @isitma                         = isnull(replace(@isitma,'','',''.''),0);

            /* ayrik indirim alanlari: diger tutarlarla ayni temizleme */
            select @splitSite                   = replace(@splitSite,(case when NOT MIN(LEN(value))>2 then '''' else ''.'' end),'''') from string_split(@splitSite,''.'');
            select @splitOwner                  = replace(@splitOwner,(case when NOT MIN(LEN(value))>2 then '''' else ''.'' end),'''') from string_split(@splitOwner,''.'');
            select @splitHakedis                = replace(@splitHakedis,(case when NOT MIN(LEN(value))>2 then '''' else ''.'' end),'''') from string_split(@splitHakedis,''.'');
            select @splitSite                   = replace(@splitSite,(case when MIN(LEN(value))>2 then '''' else '','' end),'''') from string_split(@splitSite,'','');
            select @splitOwner                  = replace(@splitOwner,(case when MIN(LEN(value))>2 then '''' else '','' end),'''') from string_split(@splitOwner,'','');
            select @splitHakedis                = replace(@splitHakedis,(case when MIN(LEN(value))>2 then '''' else '','' end),'''') from string_split(@splitHakedis,'','');
            DECLARE @NEWsplitSite money         = isnull(TRY_CONVERT(money, replace(@splitSite,'','',''.'')),0);
            DECLARE @NEWsplitOwner money        = isnull(TRY_CONVERT(money, replace(@splitOwner,'','',''.'')),0);
            DECLARE @NEWsplitHakedis money      = isnull(TRY_CONVERT(money, replace(@splitHakedis,'','',''.'')),0);

            DECLARE @NEWtemizlik money          = (case when isnumeric(@temizlik)=1 then cast(@temizlik as money) else 0 end);
            DECLARE @NEWelektrik money          = (case when isnumeric(@elektrik)=1 then cast(@elektrik as money) else 0 end);
            DECLARE @NEWisitma money            = (case when isnumeric(@isitma)=1 then cast(@isitma as money) else 0 end);

            /* eskifiyat toplamdan kucukse indirim yok (30.11.2026, villavillam #99207): panelde villa / tarih degisince
               toplam yeniden hesaplaniyor, eskifiyat eski (indirimli rezervasyonun liste fiyati) kaliyordu. Eksi indirim
               indirim_site olarak kardan dusulunce kar sisiyor, ev sahibi hakedisi eksiye dusuyordu. */
            if @NEWsatisbedeli < @NEWtoplamtutar SET @NEWsatisbedeli = @NEWtoplamtutar;
            SET @indirim                        = @NEWsatisbedeli-@NEWtoplamtutar;
            SET @indirim                        = (case when @indirim=-1 or @indirim=1 then 0 else @indirim end);

            SET @ekstraUcretler                 = @NEWtemizlik+@NEWelektrik+@NEWisitma;
            /* indirimi kim karsiladi (ortak model): ayrik tutarlar, toplamlari gercek indirime esitse (yuvarlama payi 2).
               Esit degilse (orn. panelden fiyat degisti, tutarlar eskide kaldi) eski bayrak mantigi. */
            if (@NEWsplitSite+@NEWsplitOwner) > 0 and abs((@NEWsplitSite+@NEWsplitOwner)-@indirim) <= 2
            begin
                SET @indirimSite                = @NEWsplitSite;
                SET @indirimEvsahibi            = @NEWsplitOwner;
            end
            else
            begin
                SET @indirimSite                = (case when @indirime_evsahibi=1 then 0 else @indirim end);
                SET @indirimEvsahibi            = (case when @indirime_evsahibi=1 then @indirim else 0 end);
            end;

            /* firma kari = site kazanci (rezervasyon detayi hakedis onizlemesi ile ayni, 19.11.2026):
               liste fiyati x komisyon% - indirimin firmaya dusen kismi. Komisyon orani yoksa firma hakedisi (ovillam),
               o da yoksa kayitlar.kar (sifirdan buyukse). Eskiden kayitlar.kar onceydi: sifir yazilmis kayitlarda kar 0 cikiyordu. */
            DECLARE @NEWkayitlarKar money       = isnull(TRY_CONVERT(money, replace(isnull(@kayitlarKar,''''),'','',''.'')),0);
            SET @kazancTutari                   = (case
                                                    when @kazancorani > 0 then @NEWsatisbedeli/100*@kazancorani-@indirimSite
                                                    when @NEWsplitHakedis > 0 then @NEWsplitHakedis
                                                    when @NEWkayitlarKar > 0 then @NEWkayitlarKar
                                                    else 0-@indirimSite
                                                  end);
            /* ev sahibine kalan = musterinin odedigi - firma kari (eskiden satis - kar: indirim kadar fazlaydi) */
            SET @evsahibiKazanc                 = @NEWtoplamtutar-@kazancTutari;
            SET @evsahibiKalan                  = @NEWonodeme-@kazancTutari;

            DECLARE @kayitlar_odeme_count int=0;
            select @kayitlar_odeme_count=count(ko.kayitid) from kayitlar_odeme ko where ko.kayitid=@kayitid;

            if @kayitlar_odeme_count=0
            begin
                insert into kayitlar_odeme(kayitid,satis_bedeli,indirim_site,indirim_evsahibi,toplam_tutar,on_odeme,kalan,ekstra_ucretler,kazanc_tutari,evsahibi_kazanc_tutari,evsahibi_kalan,doviz,kur)
                values (@kayitid,@NEWsatisbedeli,@indirimSite,@indirimEvsahibi,@NEWtoplamtutar,@NEWonodeme,@NEWkalan,@ekstraUcretler,@kazancTutari,@evsahibiKazanc,@evsahibiKalan,@doviz,@kur);
            end
            else
            begin
                update kayitlar_odeme
                set
                    satis_bedeli                    = @NEWsatisbedeli,
                    indirim_site                    = @indirimSite,
                    indirim_evsahibi                = @indirimEvsahibi,
                    toplam_tutar                    = @NEWtoplamtutar ,
                    on_odeme                        = @NEWonodeme,
                    kalan                           = @NEWkalan,
                    ekstra_ucretler                 = @ekstraUcretler,
                    kazanc_tutari                   = @kazancTutari,
                    evsahibi_kazanc_tutari          = @evsahibiKazanc,
                    evsahibi_kalan                  = @evsahibiKalan,
                    doviz                           = @doviz,
                    kur                             = @kur,
                    modifedDate                     = getdate()
                where kayitid=@kayitid;
            end;

        end;

    END;
    ';

    /* Kolon varligina gore yer tutucular: olmayan kolon NULL olur, trigger her sitede kurulur. */
    /* Ayrik tutarlar: kolon sayisal (money) ise ondaliksiz tam sayi metni verilir. Eskiden money -> '1980.00' -> fnTemizle
       (bazi sitelerde noktayi siler) -> 198000 oluyordu; toplam indirime esit cikmadigi icin bolusum yok sayilip indirimin
       tamami firmaya yaziliyordu (villavillam #99344, 30.11.2026). Metin kolonlarda eski temizleme. */
    SET @tsql = REPLACE(@tsql, N'{{SPLIT_SITE}}', CASE WHEN COL_LENGTH(N'[dbo].[kayitlar]', N'sitesahibi_indirimi') IS NULL THEN N'NULL'
            WHEN (SELECT TYPE_NAME(c.system_type_id) FROM sys.columns c WHERE c.object_id = OBJECT_ID(N'[dbo].[kayitlar]') AND c.name = N'sitesahibi_indirimi')
                 IN (N'money', N'smallmoney', N'decimal', N'numeric', N'float', N'real', N'int', N'bigint', N'smallint')
            THEN N'CONVERT(nvarchar(50), CONVERT(bigint, ROUND(sitesahibi_indirimi, 0)))'
            ELSE N'dbo.fnTemizle(CONVERT(nvarchar(50), sitesahibi_indirimi))' END);
    SET @tsql = REPLACE(@tsql, N'{{SPLIT_OWNER}}', CASE WHEN COL_LENGTH(N'[dbo].[kayitlar]', N'evsahibi_indirimi') IS NULL THEN N'NULL'
            WHEN (SELECT TYPE_NAME(c.system_type_id) FROM sys.columns c WHERE c.object_id = OBJECT_ID(N'[dbo].[kayitlar]') AND c.name = N'evsahibi_indirimi')
                 IN (N'money', N'smallmoney', N'decimal', N'numeric', N'float', N'real', N'int', N'bigint', N'smallint')
            THEN N'CONVERT(nvarchar(50), CONVERT(bigint, ROUND(evsahibi_indirimi, 0)))'
            ELSE N'dbo.fnTemizle(CONVERT(nvarchar(50), evsahibi_indirimi))' END);
    SET @tsql = REPLACE(@tsql, N'{{SPLIT_HAKEDIS}}', CASE WHEN COL_LENGTH(N'[dbo].[kayitlar]', N'evsahibi_hakedis') IS NULL THEN N'NULL'
            WHEN (SELECT TYPE_NAME(c.system_type_id) FROM sys.columns c WHERE c.object_id = OBJECT_ID(N'[dbo].[kayitlar]') AND c.name = N'evsahibi_hakedis')
                 IN (N'money', N'smallmoney', N'decimal', N'numeric', N'float', N'real', N'int', N'bigint', N'smallint')
            THEN N'CONVERT(nvarchar(50), CONVERT(bigint, ROUND(evsahibi_hakedis, 0)))'
            ELSE N'dbo.fnTemizle(CONVERT(nvarchar(50), evsahibi_hakedis))' END);

    EXEC(@tsql);
END;
GO

-- =====================================================================================
-- kayitlar_odeme TOPLU YENIDEN HESAPLAMA (eski kayitlar icin): setup-kayitlar-odeme-yeniden-hesapla.sql
-- SSMS'te elle calistirilir; once @uygula = 0 ile onizleme, yedek, sonra @uygula = 1.
-- (Eskiden burada yorumlu cursor blogu vardi; trigger'in yeni mantigiyla o dosyaya tasindi.)
-- =====================================================================================




/* =====================================================================
   sezonlar_history + trg_sezonlar_audit_to_history
   - Sadece dbo.sezonlar ve dbo.sezonlar_history ikisi de varsa calisir.
   - sezonlar'da olup history'de olmayan kolonlar history'ye eklenir
     (ayni tip, NULL). Mevcut kolonlara ve dataya dokunulmaz.
   - Trigger, iki tabloda da olan kolonlarla (sezonlar sirasiyla) acik
     kolon listesiyle yeniden olusturulur. Sitede isitmaHizmetDisi gibi
     bir kolon yoksa listeye girmez, hata vermez.
   - Yeni kolon eklendiginde setup'i tekrar calistirmak yeterli.
===================================================================== */
IF OBJECT_ID(N'[dbo].[sezonlar]', N'U') IS NOT NULL
    AND OBJECT_ID(N'[dbo].[sezonlar_history]', N'U') IS NOT NULL
BEGIN
    DECLARE @HistoryAddSql NVARCHAR(MAX);

SELECT @HistoryAddSql =
       (
           SELECT N'ALTER TABLE [dbo].[sezonlar_history] ADD ' + QUOTENAME(c.name) + N' '
                      + CASE
                            WHEN t.name IN (N'nvarchar', N'nchar')
                                THEN t.name + N'(' + CASE WHEN c.max_length = -1 THEN N'max' ELSE CAST(c.max_length / 2 AS NVARCHAR(10)) END + N')'
                            WHEN t.name IN (N'varchar', N'char', N'varbinary', N'binary')
                                THEN t.name + N'(' + CASE WHEN c.max_length = -1 THEN N'max' ELSE CAST(c.max_length AS NVARCHAR(10)) END + N')'
                            WHEN t.name IN (N'decimal', N'numeric')
                                THEN t.name + N'(' + CAST(c.precision AS NVARCHAR(10)) + N',' + CAST(c.scale AS NVARCHAR(10)) + N')'
                            WHEN t.name IN (N'datetime2', N'time', N'datetimeoffset')
                                THEN t.name + N'(' + CAST(c.scale AS NVARCHAR(10)) + N')'
                            ELSE t.name
                      END
                      + N' NULL;' + NCHAR(10)
FROM sys.columns c
    INNER JOIN sys.types t ON t.user_type_id = c.system_type_id
WHERE c.object_id = OBJECT_ID(N'[dbo].[sezonlar]')
  AND c.is_computed = 0
  AND t.name <> N'timestamp'
  AND c.name NOT IN (N'history_id', N'action', N'actionGuid', N'actionDate')
  AND COL_LENGTH(N'[dbo].[sezonlar_history]', c.name) IS NULL
ORDER BY c.column_id
    FOR XML PATH(''), TYPE
    ).value('.', 'NVARCHAR(MAX)');

IF @HistoryAddSql IS NOT NULL AND LEN(@HistoryAddSql) > 0
        EXEC sys.sp_executesql @HistoryAddSql;
END;
GO

IF OBJECT_ID(N'[dbo].[trg_sezonlar_audit_to_history]', N'TR') IS NOT NULL
    AND OBJECT_ID(N'[dbo].[sezonlar_history]', N'U') IS NOT NULL
BEGIN
DROP TRIGGER [dbo].[trg_sezonlar_audit_to_history];
END;
GO

IF OBJECT_ID(N'[dbo].[sezonlar]', N'U') IS NOT NULL
    AND OBJECT_ID(N'[dbo].[sezonlar_history]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[sezonlar]', N'id') IS NOT NULL
BEGIN
    DECLARE @Cols NVARCHAR(MAX);

SELECT @Cols = STUFF(
        (
            SELECT N', ' + QUOTENAME(c.name)
            FROM sys.columns c
            WHERE c.object_id = OBJECT_ID(N'[dbo].[sezonlar]')
              AND c.is_computed = 0
              AND c.name NOT IN (N'history_id', N'action', N'actionGuid', N'actionDate')
              AND COL_LENGTH(N'[dbo].[sezonlar_history]', c.name) IS NOT NULL
            ORDER BY c.column_id
            FOR XML PATH(''), TYPE
    ).value('.', 'NVARCHAR(MAX)'), 1, 2, N'');

DECLARE @TriggerSql NVARCHAR(MAX) = N'
CREATE TRIGGER [dbo].[trg_sezonlar_audit_to_history]
    ON [dbo].[sezonlar]
    AFTER UPDATE, DELETE
AS
BEGIN
    SET NOCOUNT ON;

    DECLARE @Guid NVARCHAR(36) = CONVERT(NVARCHAR(36), NEWID());
    DECLARE @Now  DATETIME2(3) = SYSUTCDATETIME();

    /* 1) GERCEK DELETE: deleted var, inserted yok */
    INSERT INTO [dbo].[sezonlar_history] ({COLS}, [action], [actionGuid], [actionDate])
    SELECT {COLS}, N''DELETE'', @Guid, @Now
    FROM deleted d
    WHERE NOT EXISTS (SELECT 1 FROM inserted i WHERE i.[id] = d.[id]);

    /* 2) UPDATE-OLD: sadece gercekten degisen satirlarin eski hali */
    ;WITH changed_old AS
    (
        SELECT {COLS} FROM deleted
        EXCEPT
        SELECT {COLS} FROM inserted
    )
    INSERT INTO [dbo].[sezonlar_history] ({COLS}, [action], [actionGuid], [actionDate])
    SELECT {COLS}, N''UPDATE-OLD'', @Guid, @Now
    FROM changed_old co
    WHERE EXISTS (SELECT 1 FROM inserted i WHERE i.[id] = co.[id]);

    /* 3) UPDATE-NEW: sadece gercekten degisen satirlarin yeni hali */
    ;WITH changed_new AS
    (
        SELECT {COLS} FROM inserted
        EXCEPT
        SELECT {COLS} FROM deleted
    )
    INSERT INTO [dbo].[sezonlar_history] ({COLS}, [action], [actionGuid], [actionDate])
    SELECT {COLS}, N''UPDATE-NEW'', @Guid, @Now
    FROM changed_new cn;
END;';

    SET @TriggerSql = REPLACE(@TriggerSql, N'{COLS}', @Cols);
EXEC sys.sp_executesql @TriggerSql;
END;
GO

-- Odeme ayarlari (Natsisa Tanimlamalar > Odeme Ayarlari; eski panel genel_ayarlar.asp "Odeme Ayarlari" sekmesi).
-- React'e gecen sitelerin bir kisminin panelinde bu sekme yok; kolonlar eklenir, mevcut panellerin davranisi degismez (NULL).
--   DefaultVirtualPosId: Finance.VirtualPos.Id, DefaultInstallment: taksite izin, DefaultInstallmentVirtualPosId: NULL = Otomatik.
IF OBJECT_ID(N'[dbo].[genel]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[genel]', N'DefaultVirtualPosId') IS NULL
BEGIN
ALTER TABLE [dbo].[genel] ADD [DefaultVirtualPosId] int NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[genel]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[genel]', N'DefaultInstallment') IS NULL
BEGIN
ALTER TABLE [dbo].[genel] ADD [DefaultInstallment] bit NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[genel]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[genel]', N'DefaultInstallmentVirtualPosId') IS NULL
BEGIN
ALTER TABLE [dbo].[genel] ADD [DefaultInstallmentVirtualPosId] int NULL;
END;
GO

-- Rezervasyonun POS / taksit secimi (site SendReservation genel varsayilanlarindan yazar; rezervasyon detayinda degistirilir).
IF OBJECT_ID(N'[dbo].[kayitlar]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[kayitlar]', N'VirtualPosId') IS NULL
BEGIN
ALTER TABLE [dbo].[kayitlar] ADD [VirtualPosId] int NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[kayitlar]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[kayitlar]', N'InstallmentVirtualPosId') IS NULL
BEGIN
ALTER TABLE [dbo].[kayitlar] ADD [InstallmentVirtualPosId] int NULL;
END;
GO

IF OBJECT_ID(N'[dbo].[kayitlar]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[kayitlar]', N'taksit') IS NULL
BEGIN
ALTER TABLE [dbo].[kayitlar] ADD [taksit] bit NULL;
END;
GO

-- Kart odeme formu (site API Garanti / Is Bankasi / Halkode CreateForm): bankanin 3D formu rezervasyonda saklanir.
IF OBJECT_ID(N'[dbo].[kayitlar]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[kayitlar]', N'paymentHtml') IS NULL
BEGIN
ALTER TABLE [dbo].[kayitlar] ADD [paymentHtml] nvarchar(MAX) NULL;
END;
GO

-- Odeme raporu notu (eski odemeraporsayfasi.asp "Rapor Not"; villavillam'da zaten var). Western'i teslim alan kisi de buraya
-- yazilir; rapor "Western · Ayse" gosterir. Bkz. ReportsController vault / vaultUpdate (rapor_not), ReservationUpdateController raporNot.
IF OBJECT_ID(N'[dbo].[kayitlar]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[kayitlar]', N'raporNot') IS NULL
BEGIN
ALTER TABLE [dbo].[kayitlar] ADD [raporNot] nvarchar(MAX) NULL;
END;
GO

-- Ozel listenin kayitli filtresi (JSON: bolge, tip, ozellik, kisiMin, kisiMax, yatakOdasi, anindaOnay, orderBy).
-- NULL: liste elle eklenen villalardan (CustomListHomes) olusur, mevcut listeler boyle kalir. Bkz. Support/CustomListFilter.php
IF OBJECT_ID(N'[dbo].[CustomList]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[CustomList]', N'FilterJson') IS NULL
BEGIN
ALTER TABLE [dbo].[CustomList] ADD [FilterJson] nvarchar(MAX) NULL;
END;
GO

-- Villa bazli promosyon kodu (config promotion_code_homes): koda bagli villalar. Kodun satiri yoksa tum villalarda gecerli.
-- Bkz. Support/PromotionCodeHomes.php
IF OBJECT_ID(N'[dbo].[promotionCodes]', N'U') IS NOT NULL
    AND OBJECT_ID(N'[dbo].[promotionCodeHomes]', N'U') IS NULL
BEGIN
CREATE TABLE [dbo].[promotionCodeHomes]
(
    [id]              int IDENTITY(1,1) NOT NULL CONSTRAINT [PK_promotionCodeHomes] PRIMARY KEY,
    [promotionCodeId] int NOT NULL,
    [homeId]          int NOT NULL,
    CONSTRAINT [UQ_promotionCodeHomes_code_home] UNIQUE ([promotionCodeId], [homeId])
);
END;
GO

-- Villa bazli odeme ayarlari (Natsisa ilan duzenle > Odeme Ayarlari). Villa basina en fazla iki satir:
--   Mode 0 = Normal (talep / rezervasyon), Mode 1 = Hemen Kirala (KiralamaTakvimi.CalendarHomes.BookableDirectly ile gelen).
-- Her alan NULL = devral: Hemen Kirala -> villanin Normal ayari -> sitenin genel ayari (Tanimlamalar > Odeme Ayarlari).
-- InstallmentVirtualPosId 0 = Otomatik (tum bankalar). Site SendReservation cozulmus degeri kayitlar'a yazar.
-- Bkz. Support/HomePaymentSettings.php, HomePaymentSettingsController.
IF OBJECT_ID(N'[dbo].[HomePaymentSettings]', N'U') IS NULL
BEGIN
CREATE TABLE [dbo].[HomePaymentSettings]
(
    [Id]                      int IDENTITY(1,1) NOT NULL CONSTRAINT [PK_HomePaymentSettings] PRIMARY KEY,
    [HomeId]                  int NOT NULL,
    [Mode]                    tinyint NOT NULL,
    [VirtualPosId]            int NULL,
    [Installment]             bit NULL,
    [InstallmentVirtualPosId] int NULL,
    [MaxInstallmentCount]     int NULL,
    [UpdatedAt]               datetime NOT NULL CONSTRAINT [DF_HomePaymentSettings_UpdatedAt] DEFAULT (getdate()),
    [UpdatedBy]               nvarchar(150) NULL,
    CONSTRAINT [UQ_HomePaymentSettings_Home_Mode] UNIQUE ([HomeId], [Mode])
);
END;
GO

-- Villaya ozel havale hesaplari: hesaplar.id listesi (virgullu, "3,7"). NULL = devral (Hemen Kirala -> villanin Normal ayari ->
-- bildirim ayarindaki hesaplar). Rezervasyona kopyalanmaz; bildirim gonderilirken okunur (ReservationdetailController mailBilgileri).
IF OBJECT_ID(N'[dbo].[HomePaymentSettings]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[HomePaymentSettings]', N'BankAccountIds') IS NULL
BEGIN
ALTER TABLE [dbo].[HomePaymentSettings] ADD [BankAccountIds] nvarchar(500) NULL;
END;
GO

-- Villanin cozulmus odeme ayari (sadece villa katmani): her zaman tek satir doner; NULL alan = sitenin genel ayarini kullan.
-- @directly = 1: Hemen Kirala satiri once, eksik alan Normal satirdan.
IF OBJECT_ID(N'[dbo].[fnHomePaymentSettings]', N'IF') IS NULL
BEGIN
    EXEC(N'
    CREATE FUNCTION [dbo].[fnHomePaymentSettings](@homeId int, @directly bit)
    RETURNS TABLE
    AS
    RETURN
    SELECT
        COALESCE(d.[VirtualPosId], n.[VirtualPosId]) AS [VirtualPosId],
        COALESCE(d.[Installment], n.[Installment]) AS [Installment],
        COALESCE(d.[InstallmentVirtualPosId], n.[InstallmentVirtualPosId]) AS [InstallmentVirtualPosId],
        COALESCE(d.[MaxInstallmentCount], n.[MaxInstallmentCount]) AS [MaxInstallmentCount]
    FROM (SELECT 1 AS [x]) s
    LEFT JOIN [dbo].[HomePaymentSettings] n ON n.[HomeId] = @homeId AND n.[Mode] = 0
    LEFT JOIN [dbo].[HomePaymentSettings] d ON d.[HomeId] = @homeId AND d.[Mode] = 1 AND @directly = 1
    ');
END;
GO

-- Rezervasyonun genel taksit ust siniri (villa odeme ayari "En fazla taksit"; tum POS'lar: banka taksit tablosu, ZiraatPay, Tiko).
-- POS'a ozel ZiraatPayMaxInstallmentCount'tan ayridir; ikisi birden doluysa kucugu gecerli. NULL = sinir yok.
IF OBJECT_ID(N'[dbo].[kayitlar]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[kayitlar]', N'MaxInstallmentCount') IS NULL
BEGIN
ALTER TABLE [dbo].[kayitlar] ADD [MaxInstallmentCount] int NULL;
END;
GO

-- Villa detayi "Bilgilendirme Kisisi": giris bilgilendirmesi gibi ev sahibi mesajlarinin alicisi.
-- 0 = Ev sahibi (varsayilan), 1 = Bakimci. guest-movements bilgilendirme_kisisi_teli kolonunu buna gore doner.
IF OBJECT_ID(N'[dbo].[homes]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[homes]', N'bilgilendirme_kisisi') IS NULL
BEGIN
ALTER TABLE [dbo].[homes] ADD [bilgilendirme_kisisi] tinyint NOT NULL
    CONSTRAINT [DF_homes_bilgilendirme_kisisi] DEFAULT 0;
END;
GO

-- Rezervasyon / teklifin geldigi reklam (UTM, gclid). Sitenin on yuz API'si yazar; rezervasyon detayi okur.
IF OBJECT_ID(N'[dbo].[ReservationAttribution]', N'U') IS NULL
BEGIN
CREATE TABLE [dbo].[ReservationAttribution] (
    [Id] int IDENTITY(1,1) NOT NULL CONSTRAINT [PK_ReservationAttribution] PRIMARY KEY,
    [KayitlarId] int NULL,
    [TeklifId] int NULL,
    [Gclid] nvarchar(255) NULL,
    [Gbraid] nvarchar(255) NULL,
    [Wbraid] nvarchar(255) NULL,
    [Fbclid] nvarchar(500) NULL,
    [UtmSource] nvarchar(200) NULL,
    [UtmMedium] nvarchar(200) NULL,
    [UtmCampaign] nvarchar(200) NULL,
    [UtmTerm] nvarchar(200) NULL,
    [UtmContent] nvarchar(200) NULL,
    [LandingPage] nvarchar(500) NULL,
    [Referrer] nvarchar(500) NULL,
    [CreatedAt] datetime NOT NULL CONSTRAINT [DF_ReservationAttribution_CreatedAt] DEFAULT (GETDATE())
);
CREATE INDEX [IX_ReservationAttribution_KayitlarId] ON [dbo].[ReservationAttribution] ([KayitlarId]);
CREATE INDEX [IX_ReservationAttribution_TeklifId] ON [dbo].[ReservationAttribution] ([TeklifId]);
END;
GO

-- Villa "Kalan odeme villanin dovizinde kalsin" (config homes_extra_fields: kalan_dovizde). 1 ise site rezervasyonu
-- villanin dovizinde kaydeder; on odeme TL cekilir, kalan dovizde sabit kalir.
IF OBJECT_ID(N'[dbo].[homes]', N'U') IS NOT NULL
    AND COL_LENGTH(N'[dbo].[homes]', N'kalan_dovizde') IS NULL
BEGIN
ALTER TABLE [dbo].[homes] ADD [kalan_dovizde] bit NOT NULL
    CONSTRAINT [DF_homes_kalan_dovizde] DEFAULT 0;
END;
GO

-- Firma Satışları raporunda elle girilen tutar / firma (kt-sales). ReservationId: Kiralama Takvimi rezervasyonu.
IF SCHEMA_ID(N'KiralamaTakvimi') IS NOT NULL
    AND OBJECT_ID(N'[KiralamaTakvimi].[FirmSales]', N'U') IS NULL
BEGIN
CREATE TABLE [KiralamaTakvimi].[FirmSales] (
    [ReservationId] int NOT NULL CONSTRAINT [PK_KiralamaTakvimi_FirmSales] PRIMARY KEY,
    [Amount] decimal(18, 2) NULL,
    [CurrencyCode] nvarchar(3) NULL,
    [FirmName] nvarchar(200) NULL,
    [IsOwn] bit NOT NULL CONSTRAINT [DF_KiralamaTakvimi_FirmSales_IsOwn] DEFAULT 0,
    [Note] nvarchar(500) NULL,
    [UpdatedOn] datetime NOT NULL CONSTRAINT [DF_KiralamaTakvimi_FirmSales_UpdatedOn] DEFAULT (GETDATE())
);
END;
GO
