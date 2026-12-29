<?php

declare(strict_types=1);

/*
 * Uygulama ayarları.
 * Sırlar (DB kullanıcı/şifre) burada DEĞİL; repo dışındaki ../api/config.php
 * dosyasından gelir. Bu dosya repoya girebilir. test4
 */

return [ 
    // true: ilan detayinda birden fazla kapak fotografi secilebilir; homes.resim'e virgulle yazilir ("a.jpg,b.jpg,c.jpg").
    // false (varsayilan): tek kapak. Villa Kiralama > Config ekranindan degistirilir.
    'homes_two_cover_images' => false,

    // true: ilan detayinda / yeni ilanda "Taslak" yok; eksik alan olsa da ilan dogrudan kaydedilir. Eksik alanlar ve
    // tamamlanma yuzdesi yine gosterilir, "eksik, yine de kaydedilsin mi?" diye sorulur. false (varsayilan): eksikse kaydedilmez.
    'homes_save_incomplete' => false,

    // true: ilan detayinda "Bilgilendirme Kisisi" (Ev sahibi / Bakimci) secimi gosterilir (homes.bilgilendirme_kisisi).
    // Simdilik sadece Natsisa Operasyon giris bilgilendirmesi kullaniyor (guest-movements bilgilendirme_kisisi_teli/ismi).
    // false (varsayilan): secim gizli, herkes ev sahibi sayilir. Villa Kiralama > Config ekranindan degistirilir.
    'homes_notify_person' => false,

    // Teklif Al / katalog villa aramasinda kisi filtresi.
    // true: secilen kisi sayisini alan tum villalar (kapasite >= kisi; 2 kisi -> 2, 3, 4, 5... kisilik).
    // false (varsayilan): eski panel (ASP) araligi; 1 -> 1-2, cift -> kisi..kisi+2 (2 -> 2-4), tek -> kisi-1..kisi+1.
    // Villa Kiralama > Config ekranindan degistirilir.
    'homes_search_capacity_at_least' => false,

    // Teklif linki suresi: true ise link olustururken sure secilince redirects.expiredMode=1 yazilir,
    // link secilen sure dolunca calismaz. Sadece sitesi bu kontrolu yapan firmalarda acilmali.
    // false (varsayilan): eskisi gibi expiredMode=0, linkler suresiz. Villa Kiralama > Config ekranindan degistirilir.
    'links_expiry_enabled' => false,

    // Teklif Al / katalog villa aramasinda varsayilan siralama.
    // false (varsayilan): gelismis siralama (tarih secilince musaitler once, kisi filtresinde kisi grubu,
    // "sadece bizde" + bosluk onceligi, sonra homes.siralama).
    // true: eski ASP panel villaAra.asp siralamasi: varsayilan homes.siralama, id; secilirse id, fiyat
    // (sqfiyat * kur, temizliksiz) ya da kisi. Villa Kiralama > Config ekranindan degistirilir.
    'homes_search_simple_order' => false,

    // Ilan tamamlanma yuzdesinde (SEO bolumu) meta basligin en az karakter sayisi. Varsayilan 10; KVK'da 5.
    // Villa Kiralama > Config ekranindan degistirilir. (Frontend'de calisma alani 47 icin 5.)
    'homes_meta_title_min_length' => 10,

    // Acik ise homes.kategori (emlak tipi alt kategorileri) eski ASP paneli gibi ', ' (virgul + bosluk) ile yazilir
    // (orn: '12, 15, 18'). Kapali (varsayilan): ',' ('12,15,18'). Sitenin kendi sorgulari kategoriyi ', ' ile
    // ariyorsa o sitede acin. Panel okurken bosluklari zaten temizler.
    'homes_kategori_comma_space' => false,

    // Acik ise fiyat / indirim / sezon / son dakika / hafta sonu / KT fiyat ice aktarma / takvim kapatma kayitlarindan sonra
    // sitenin on yuz HTML cache'i ({siteRoot}/HtmlCache, cache.php) eski ASP panel (asp_scripts/cacheScripts.asp) gibi silinir:
    // liste sayfalari (HtmlCache/l, tip / destinations url'leri, HtmlCacheFile/listingLinks.html) + villanin detay klasorleri.
    // Kapali (varsayilan): cache'e dokunulmaz. Villa Kiralama > Config ekranindan degistirilir. Bkz. src/Support/HtmlCacheCleaner.php
    'html_cache_clear' => false,

    // Sitenin kok klasoru (HtmlCache bunun altinda). Bos (varsayilan): backend-api'nin bir ust klasoru.
    'html_cache_root' => '',

    // true: villa adi donen yerlerde (ilan listesi, katalog, rezervasyonlar, raporlar...) ad yerine homes.evkodu gosterilir;
    // evkodu bossa ad kullanilir. false (varsayilan): villa adi. Villa Kiralama > Config ekranindan degistirilir.
    'homes_title_use_code' => false,

    // true (varsayilan): Ilanlar > Bolge Yonetimi'nde bolge gorseli yukleme alani gosterilir; dosya uploads/ kokune
    // kaydedilir, adi destinations.resim kolonuna yazilir (kolon yoksa alan yine gizli). false: alan yok, resim yazilmaz.
    // Villa Kiralama > Config ekranindan degistirilir.
    'destinations_image_upload' => false,

    // true: Ilanlar > Bolge Yonetimi detayinda "Kisa Aciklama" alani gosterilir; destinations.kisa_icerik kolonundan
    // okunur ve ona yazilir (kolon yoksa alan yine gizli). false (varsayilan): alan yok, kolona dokunulmaz.
    // Villa Kiralama > Config ekranindan degistirilir.
    'destinations_short_description' => false,

    // true: Ilanlar > Kategoriler detayinda "Kategori Ikonu" yukleme alani gosterilir (SVG/PNG/WEBP/JPEG); dosya uploads/
    // kokune kaydedilir, adi tip.icon kolonuna yazilir (site ana sayfa kategori kutucuklari ve hikayeler bunu kullanir).
    // false (varsayilan): alan yok. Villa Kiralama > Config ekranindan degistirilir.
    'categories_icon_upload' => false,

    // true (varsayilan): SEO bolumlerinde "Anahtar Kelimeler" (meta keywords) alani gosterilir ve SEO puanina sayilir.
    // false: alan panelde hic yokmus gibi davranir: ilan / bolge / kategori / sayfa / blog SEO bolumlerinde ve toplu
    // duzenlemede gosterilmez, SEO puanina (homes.seo_yuzdesi, bkz. src/Support/HomesSeoScore.php) ve tamamlanma
    // durumuna sayilmaz. Kayitli keywords degerlerine dokunulmaz. Villa Kiralama > Config ekranindan degistirilir.
    'seo_meta_keywords' => true,

    // true: sitenin on yuzu aktif ama yayin tarihi (sayfalar.tarih) ileride olan blog yazisini tarihi gelene kadar gizliyor.
    // Panelde ileri tarih secilince yazi otomatik aktif olur ve "Zamanlandi" gosterilir. Sadece destekleyen sitede acin
    // (villaciniz); digerlerinde yazi hemen yayina girer. Villa Kiralama > Config ekranindan degistirilir.
    'blog_scheduling' => false,

    // true: Sayfalar (CMS), Emlak Kategorileri ve Bolge Yonetimi duzenleme ekranlarinda "Sikca Sorulan Sorular" bolumu
    // gosterilir; sorular dbo.faq tablosundan okunur/yazilir (islm 'sayfa' / 'kategori' / 'bolge', cat = oge id, site).
    // false (varsayilan): bolum yok, faq tablosuna dokunulmaz. Villa Kiralama > Config ekranindan degistirilir.
    // Bkz. src/Controller/FaqController.php
    'faq_management' => false,

    // true: Icerik Yonetimi > Resmi Tatiller ekrani acilir (dbo.ResmiTatiller; simdilik sadece Villacınız). Tatiller sitedeki
    // resmi tatil yil sayfasinda ve tatil planlayicida gosterilir. false (varsayilan): menude yok, uclar FEATURE_DISABLED
    // doner, tabloya dokunulmaz. Villa Kiralama > Config ekranindan degistirilir. Bkz. src/Controller/PublicHolidaysController.php
    'public_holidays' => false,

    // true: promosyon kodu sadece secilen villalarda gecerli olabilir. Promosyon Kodlari ekraninda "Gecerli villalar"
    // secimi cikar; secim dbo.promotionCodeHomes'a yazilir (kolon setup'i olusturur). Villa secilmeyen kod eskisi gibi tum
    // villalarda gecerlidir. Fiyat hesabi (calculate) kodu secilmeyen villada uygulamaz.
    // false (varsayilan): secim yok, tablo okunmaz; tum kodlar tum villalarda gecerli. Villa Kiralama > Config ekranindan
    // degistirilir. Bkz. src/Support/PromotionCodeHomes.php
    'promotion_code_homes' => false,

    // true: ilan detayinda "Odeme Ayarlari" bolumu cikar; villaya ozel POS / taksit ayari dbo.HomePaymentSettings'e yazilir
    // (kolon setup'i olusturur). Sadece sitesi bu tabloyu okuyan firmalarda acin (Villacınız, Villavillam).
    // false (varsayilan): bolum gosterilmez, ayar kaydedilemez; daha once kaydedilmis villa ayarlari silinmez ve gecerli kalir.
    // Villa Kiralama > Config ekranindan degistirilir. Bkz. src/Controller/HomePaymentSettingsController.php
    'home_payment_settings' => false,

    // Ilan detayinda (yeni ilan / duzenleme) gosterilecek site-ozel ek homes alanlari. Her panelde olmayan alanlar
    // oldugu icin varsayilan bos; Villa Kiralama > Config ekranindan secilir. Katalog: src/Support/HomesExtraFields.php
    // takvimadi, orj_ad, ekstra, rez_takibi, rez_takip_yeri, rez_takip_yeri_adi, oda_sayisi, m2, kat_sayisi,
    // isitma, klima, otopark, internet, sadece_bizde, kur, fiyat_notu (site sonekli), takvimNotu (site sonekli), harita,
    // takvim_kurallari (rules -> rulesHomes).
    // fiyata_dahil / fiyata_dahilolmayan (dahilOlanlar / dahilOlmayanlar -> homes kolonu "1# 2# 3"; ilan ekraninda "+" ile
    // yeni madde eklenir: /price-includes).
    // homes'ta kolonu olmayan alan secilse de gosterilmez/yazilmaz.
    'homes_extra_fields' => [],

    // Ev kodu (homes.evkodu). mode: off (ilan ekraninda alan yok, otomatik yok; varsayilan) | manual (alan var, elle)
    // | auto (alan var; bos birakilirsa kayitta format'a gore verilir, dolu kod ezilmez). format belirtecleri:
    // {id}, {id+N}, {bolge_harf} (emlak bolgesi basliginin ilk harfi), {bolge}, {tip_prefix} (tip.prefix).
    // ovillam: ['mode' => 'auto', 'format' => '{bolge_harf}-{id+1000}'], villavillam: 'VR-{id}'. Bkz. src/Support/HomesCode.php
    // target: evkodu (varsayilan) | baslik (kod sitenin basligi olur: baslik = kod, {-evkodu-} koda cevrilir, yeni ilanda
    // url = kod; villa adi homes.villaadi'de). garantivillam: ['mode' => 'auto', 'target' => 'baslik', 'format' => '{tip_prefix}-{id+10000}']
    // url: true (sadece target evkodu): yeni ilanda url = kod, {-evkodu-} = kod, baslik'a dokunulmaz. KVK: ['mode' => 'auto', 'format' => 'KVK-{id+10000}', 'url' => true]
    'homes_code' => ['mode' => 'off', 'format' => '{bolge_harf}-{id+1000}'],

    // Yeni ilanda bos (0 fiyatli) aylik sezon satirlari (eski panel yeni_emlak_ekle gibi). enabled: ilan ekleme
    // ekraninda "Bos sezon olustur" secenegi (yil + baslangic ayi) gorunur; nights: satirlarin min. gecesi (panel 7).
    // Her site icin acilir, ayni ayla cakisan sezon varsa o ay atlanir. Bkz. src/Support/HomesEmptySeasons.php
    'homes_empty_seasons' => ['enabled' => false, 'nights' => 7],

    // true: villa fotograflari yeni CDN yapisiyla doner: {Cdn}/property/{boyut}/{villaId}/{dosya}
    // (ilan detayi/listesi, yukleme cevabi, rezervasyonlar, mail resmi, Kiralama Takvimi). Sadece sitenin CDN resizer'i
    // bu yapiyi destekliyorsa ac (bkz. natsisa/docs/devir/resizer). false (varsayilan): /uploads/small/{dosya}.
    'homes_image_property_urls' => false,

    // Villa indirimlerinde "Indirim Turu" secimi (indirimler.discountType: 1 Acenta, 2 Ev Sahibi, 3 Genel).
    // false: ilan ekraninda secim gizlenir, her indirim Genel (3) yazilir. ovillam: false (site her indirimi Genel boler,
    // rezervasyonda firma / villa sahibi tutarlari elle duzeltilir).
    'homes_discount_type' => true,

    // Villa indirimlerinde sahte oran (indirimler.sahte_oran): acilirsa ilan ekraninda ve ilan takviminde indirim
    // eklerken gercek oranin yaninda "Gosterilecek (sahte) oran" girilir; fiyat hesabinda site eski fiyati bu oranla
    // ustu cizili gosterir (CalculateController: SahteIndirimTutari). Kapaliysa (varsayilan) alan gizli, sahte oran 0
    // yazilir. Villa Kiralama > Config ekranindan degistirilir.
    'homes_fake_discount' => false,

    // true: ilan detayinda (Ozellikler sekmesi) "One Cikan Ozellikler" secimi gosterilir (oneCikanOzellikler tablosu ->
    // homes.onecikan, virgullu id); varsayilan acik. false: bolum gizli, kayitli secimler korunur (ilan kaydi degistirmez).
    // Villa Kiralama > Config ekranindan degistirilir.
    'homes_featured_features' => true,

    // Villa silinince / pasife alininca URL'si (homes.url) yonlendirme tablosuna "410 Gone" olarak yazilir
    // (ayni URL'nin kaydi varsa kodu 410 yapilir). Tekrar aktif edilince o 410 kaydi silinir.
    // Bkz. App\Support\HomesGoneRedirect. Villa Kiralama > Config ekranindan degistirilir.
    'homes_gone_redirect' => true,

    // WhatsApp grup adi kolonu. false (varsayilan): yazarken homes.whatsapp_grup, okurken whatsapp_grup (bossa rez_takip_yeri_adi).
    // true: hem okuma hem yazma homes.rez_takip_yeri_adi (eski panelin "Whatsapp Grubu Adi"; orn. Villahanem).
    // Sitenin config'inde WhatsappColumnName sabiti tanimliysa bu ayar yok sayilir. Villa Kiralama > Config ekranindan degistirilir.
    'homes_whatsapp_rez_takip' => false,

    // Gercek villa adi kolonu. false (varsayilan): homes.baslik (homes_code "Baslik ve adres" ise once homes.villaadi).
    // true: once homes.orj_ad (eski panelin "Villanin Orjinal Adi"; orn. KVK'da baslik uzun ilan basligi), bossa yukaridaki.
    // Ilan listesindeki "Villa Adi (Gercek)" kolonu ve rezervasyonlardaki gercek villa adi bunu kullanir.
    // Acikken ilan ekleme / duzenlemede (ASP panel gibi) "Villanin Orjinal Adi" alani ek alanlarda secilmese de cikar, orj_ad'a yazilir.
    'homes_real_name_orj_ad' => false,

    // Villanin sitedeki adi (ilan listesindeki "Ad" kolonu, site aramasi / villa listesi basligi). false (varsayilan): homes.baslik.
    // true: homes.orj_ad doluysa orj_ad, bossa homes.baslik. orj_ad kolonu sitede yoksa ayar yok sayilir.
    // homes_title_use_code acikken kod yine once gelir.
    'homes_site_name_orj_ad' => false,

    // "Villanin Orjinal Adi" (homes.orj_ad) alani referans linki olarak kullaniliyor mu (bazi siteler bu alana villanin referans linkini yazar).
    // false (varsayilan): orj_ad villa adidir; ilan aramasinda (ilanlar listesi, paneldeki ust genel arama) aranir, genel aramada gosterilir.
    // true: ilan ekraninda alanin adi "Referans Linki" olur; orj_ad'da aranmaz ve listede original_name bos doner.
    // homes_real_name_orj_ad / homes_site_name_orj_ad acikken villa adi zaten orj_ad'dan geldigi icin o ad etkilenmez.
    'homes_orj_ad_reference_link' => false,

    // Belge no (bakanlik belge numarasi) ilan kaydinda nereye yazilir. false (varsayilan): sadece kanun7464.gavelBelgeNo.
    // true: kanun7464.gavelBelgeNo'ya ek olarak homes.gavelBelgeNo'ya da (eski panel bazi sitelerde homes'a yaziyor).
    // Acikken ilan detayinda kanun7464'te belge no yoksa homes.gavelBelgeNo gosterilir.
    'homes_belge_no_homes' => false,

    // Villa indirim turleri (indirimler.discountType); degerlerin anlami siteye gore degisir. Bkz. src/Support/HomesDiscountTypes.php
    //   options: value, label, payer (rezervasyonda kim karsilar: site | ev_sahibi | genel),
    //            base (price | commission: fiyat x KO x oran | owner_share: fiyat x (100 - KO) x oran).
    //   kiralikvillakalkanda: ['default' => 1, 'options' => [
    //       ['value' => 1, 'label' => 'Genel İndirim', 'payer' => 'genel'],
    //       ['value' => 2, 'label' => 'Acenta İndirimi', 'payer' => 'site'],
    //       ['value' => 3, 'label' => 'Ev Sahibi İndirimi', 'payer' => 'ev_sahibi', 'base' => 'owner_share']]]
    //   garantivillam: ['default' => 1, 'options' => [
    //       ['value' => 1, 'label' => 'Genel İndirim', 'payer' => 'genel'],
    //       ['value' => 2, 'label' => 'Acenta İndirimi', 'payer' => 'site', 'base' => 'commission']]]
    'homes_discount_types' => [
        'enabled' => true,
        'default' => 3,
        'options' => [
            ['value' => 1, 'label' => 'Acenta İndirimi', 'payer' => 'site', 'base' => 'price'],
            ['value' => 2, 'label' => 'Ev Sahibi İndirimi', 'payer' => 'ev_sahibi', 'base' => 'price'],
            ['value' => 3, 'label' => 'Genel İndirim', 'payer' => 'genel', 'base' => 'price'],
        ],
    ],

    // true: hata detayları yanıta eklenir. Canlıda false olmalı.
    'debug' => true,

    // Silinen rezervasyonun dolu.durum kodu. Çoğu sitede 5; bazı sitelerde -1.
    // -1 kullanan sitede app.local.php içinde 'reservation_deleted_status' => -1 yapılır.
    // API dışarıya her zaman 5 (Silindi) döner ve 5 kabul eder; veritabanına bu değer yazılır/okunur.
    'reservation_deleted_status' => 5,

    // Belge sure tipinin tutuldugu kanun7464 kolonu (ilan listesi filtresi, ilan detayi, belge yonetimi).
    // 'belgeSuresiTipi': 1 suresiz, 2 sureli (varsayilan).
    // 'GavelBelgeSureli': 0 suresiz, 1 sureli. Villa Kiralama > Config ekranindan degistirilir.
    'gavel_duration_column' => 'belgeSuresiTipi',

    // Villa listesi (/homes, katalog / Teklif Olustur) tarihli arama: Fn_yenifiyathesapla 0 dondurdugunde
    // false (varsayilan): villa elenir.
    // true: eski panelin Fn_yenifiyathesapla2 fiyati kullanilir; onda fiyati olan villa listelenir (orn. KayakoyVillas'ta
    // satisa kapali villalar; sonuc ve fiyat eski panel villaAra.asp ile ayni). Sezon fiyati olmayan villa yine gelmez.
    // Villa Kiralama > Config ekranindan degistirilir.
    'homes_search_include_zero_price' => false,

    // BTRANS taşınmaz kodu öneki (XML <siteKodu>, liste ve Excel'deki "Taşınmazın Sitedeki Kodu").
    // Kod = önek + '-' + homes.id  (örn. 'EK' -> 'EK-123'). Boş bırakılırsa önek eklenmez, kod yalnızca homes.id olur.
    // Yalnızca harf, rakam, '_' ve '-' kullanılır. Siteye göre app.local.php içinde ya da Config ekranından değiştirilir.
    'btrans_property_code_prefix' => '',

    // BTRANS kayıt listesinde sanal POS filtresi (btrans.asp sanal_pos). true iken /btrans/records
    // sanal_pos=1,2 parametresiyle yalnızca seçilen POS'larla ödenen rezervasyonları listeler; false iken parametre yok sayılır.
    'btrans_sanal_pos_filter' => false,

    // Ozel listelerin (CustomList) sayfasinin acildigi sayfalar.cat degeri (eski panel CustomListAdd).
    // Panel site 3 icin 436, digerleri icin 391 kullanir; farkli sitede app.local.php icinde override edilir.
    'custom_list_page_category' => 391,
    'custom_list_page_categories' => [3 => 436],
    // Filtreli ozel liste (CustomList.FilterJson) acik olan site id'leri; true tum siteler. Sitenin API'si de
    // FilterJson'u okumali (hepsivilla-api app/helper/custom-list-filter.php), yoksa liste sitede bos gorunur.
    'custom_list_filter_sites' => [],

    // IIS hata sayfalarını yutmasın diye her yanıtı HTTP 200 döndür.
    // Standart HTTP kodlarına dönmek için false yap.
    'force_http_200' => true,

    // CORS: izin verilen origin.
    'cors_origin' => '*',

    // Uygulamanın yayınlandığı alt yol. Kök dizinse '' bırak.
    // Örn: https://web.villakilavuzu.com/backend-api  ->  '/backend-api'
    'base_path' => '/backend-api',

    // Guest movements listesinde homes.id eslesmesi.
    // false: dolu.emlak, true: kayitlar.evid kullanilir.
    'guest_movements_home_id_column' => false,

    // true ise Guest movements listesinde ev sahibi adi/teli bos geldiginde
    // homes.BakimciAd ve homes.BakimciTel fallback olarak kullanilir.
    'guest_movements_use_caretaker_owner_fallback' => false,

    // Guest movements listesindeki google_yorum_linki kolonu: sitenin Google isletme yorum adresi
    // (orn. https://g.page/r/XXXX/review). Bos birakilirsa kolon bos gelir. Natsisa Operasyon cikis/yorum sablonlari kullanir.
    'guest_movements_google_review_url' => '',

    // Link olustururken redirect hedefinde kullanilan arama sayfasi sorgusu.
    // Sorgu ilk satirdaki "url" alanindan arama sayfasi yolunu okumalidir.
    'links_search_page_query' => 'SELECT url FROM sayfalar WHERE id = 229',

    // Doluysa link olustururken DB'den sayfa URL'si okumak yerine direkt bu URL kullanilir.
    // Bos birakilirsa links_search_page_query ile mevcut davranis devam eder.
    // Ornekler: '/arama', 'https://www.site.com/arama'
    'links_search_page_url' => '',

    // Sitenin arama sayfasi URL / path ayari (siteId => arama URL).
    // /backend-api/site-url ve /backend-api/mail-site uclarinda alan adinin yaninda search_url
    // ve tam baglanti (search_page_url) olarak doner.
    // Deger sadece path (orn: 'arama-sonuclari', '/arama') veya tam URL (orn: 'https://www.site.com/arama') olabilir.
    // Panelden local-settings uzerinden veya app.local.php icinde site bazli override edilebilir.
    'site_search_url' => [
        1 => 'arama-sonuclari',
    ],

    // Sitenin arama sorgu parametreleri (siteId => parametre adlari, dizi tipi ve format).
    // Parametre adlari: start, end, adult, child, baby, min, max, region, type.
    // Bos string birakilan parametre sorguya dahil edilmez ve default deger verilmez.
    // formatting: parametre ozel formatlari (orn: {"start": "Y-m-d", "end": "Y-m-d"}). Bos birakilan alanlar formatting listesine eklenmez.
    // use_mutliple_for_array_query: true ise dizi parametreleri ayni isim tekrarlanarak eklenir (orn: bolge=17&bolge=21).
    // false ise virgul ile birlestirilerek eklenir (orn: bolge=55,17).
    'site_search_params' => [
        1 => [
            'start' => 'start',
            'end' => 'end',
            'adult' => 'yetiskin',
            'child' => 'cocuk',
            'baby' => 'bebek',
            'min' => 'min',
            'max' => 'max',
            'region' => 'bolge',
            'type' => 'type',
            'use_mutliple_for_array_query' => false,
            'formatting' => [
                'start' => 'Y-m-d',
                'end' => 'Y-m-d',
            ],
        ],
    ],

    // Rezervasyon filtrelerinde acenta_users tablosundan alt acentalar cekilsin mi?
    'reservation_filters_use_acenta_users' => false,

    // Logda 3 -> 4 gecisi olan iptal rezervasyonlar icin durum=7 filtresi.
    'reservation_filters_use_status_log' => false,

    // Rezervasyon listesinde "gorevli" alani: true ise villanin ev sahibi (kullanici.ad + soyad, homes.evsahibi),
    // false ise villanin bakimcisi (homes.bakimciad). Bossa (ya da kolon yoksa) kayitlar.gorevli.
    'reservations_assignee_is_owner' => false,

    // Rezervasyon detayinda islem_kaydi tablosundan belge gecmisi cekilsin mi?
    'reservation_detail_use_islem_kaydi' => true,

    // Homes management ekraninda opsiyonel homes kolonlari varsa true, yoksa false.
    // Ilan listesindeki "Isaretler" kolonu (eski panel emlak_yonetimi.asp isaretleri) bu ayarlarla gelir:
    // kapali isaret listede gosterilmez ve homes-management/flag ile yazilamaz. Acik olsa da kolon yoksa gosterilmez.
    'homes_management_use_showcase_column' => false,       // vitrin
    'homes_management_use_favorite_column' => false,       // favori
    'homes_management_use_opportunity_column' => false,    // firsat
    'homes_management_use_villa_of_month_column' => false, // ayinVillasi
    'homes_management_use_villa_of_day_column' => false,   // gununVillasi

    // Homes management iptal sarti select'i icin sayfalar{dbtable}.id degeri.
    // Siteye gore degisirse app.local.php icinde [1 => 4, 2 => 12] gibi override edilebilir.
    'homes_management_cancellation_policy_page_id' => 4,

    // Rezervasyon bildirimlerindeki ödeme linkleri için sayfalar{dbtable}.id değerleri (iptal şartlarıyla aynı yapı).
    // Siteye göre değişirse app.local.php içinde [1 => 22, 2 => 30] gibi verilebilir. 0 ya da sayfa bulunamazsa
    // genel{dbtable} tablosundaki kartileodeUrl / havaleUrl alanı denenir (ovillam paneli linkleri oradan kurar).
    // Kart: {domain}/{sayfa url}?_={idHash(id)}&authKey={idHash(id_email)} (panel aktif_pasif.asp siparis_1 ile aynı).
    // Havale: {domain}/{sayfa url} (parametresiz) ve aynı parametrelerle havaleParametreli (ovillam: Havale Bildirim Formu).
    'reservation_payment_card_page_id' => 22,
    'reservation_payment_transfer_page_id' => 3,
    // E-postalardaki "İptal Şartlarını okumak için buraya tıklayın" linkinin sayfası (sayfalar{dbtable}.id).
    // Panel bağlantı sorgusu: (Select url from sayfalar{dbtable} where id=24) as iptalurl. 0 ya da bulunamazsa
    // genel{dbtable}.iptalUrl kolonu denenir. Siteye göre app.local.php içinde [1 => 24, 2 => 30] gibi verilebilir.
    'reservation_cancellation_page_id' => 24,
    // Belge şablonlarındaki {{site_kiralama_sozlesmesi}} metninin sayfası (sayfalar{dbtable}.id). 0: url'si
    // "kiralama-sozlesmesi" / "rental-agreement" olan sayfa (panel belgeler/sozlesme.asp). Kayaköy kiralama.asp: 25.
    // {{site_iptal_sartlari}} içeriği reservation_cancellation_page_id sayfasından okunur.
    'reservation_rental_agreement_page_id' => 0,
    // Onay e-postasındaki "Rezervasyonlarım" / "Misafir Bilgilerini Doldur" linkinin sayfası (sayfalar.id).
    'reservation_my_reservations_page_id' => 3,

    // Rezervasyon e-postalarındaki panel farkları (reservationdetail mailBilgileri). app.local.php içinde verilir;
    // verilmeyen alt anahtar varsayılanda kalır.
    //   bank_html_style:           'modern' (vv: odeme_bekliyor.txt kutuları) | 'classic' (ovillam:
    //                              odemeBekliyorMailSablonGetir tablo satırları; dış tablo ve başlık şablonda).
    //   active_bank_accounts_only: true ise sadece hesaplar.aktif = 1 olanlar (ovillam paneli böyle).
    //   relative_url_base:         mailsablon metnindeki "../../../../../" yerine yazılan adres (panel UrlDuzenle,
    //                              örn. 'https://web.ovillam.com/'). Boşsa sitenin adresi (genel.domain) kullanılır.
    //   link_params:               ödeme / Rezervasyonlarım link parametreleri. 'auth_key' (varsayılan):
    //                              ?_=idHash(id)&authKey=idHash(id_email). 'rez_email': eski ASP ön yüz
    //                              (evinikirala htmlsablon) ?rez={id}&email={email}; Rezervasyonlarım linki de aynı parametrelerle.
    //   signature_url:             belgelerdeki imza resmi ({{site_imza}}). Tam adres ya da CDN'e göre yol
    //                              ('uploads/imza.jpg' -> https://cdn.site.com/uploads/imza.jpg). Boşsa değişken boş.
    //   payment_row_badges:        ödeme satırlarında "Kredi Kartı - Havale" / "Nakit - Havale" etiketleri (ovillam: true).
    //   cleaning_label:            temizlik satırının adı (ovillam: 'Kısa Süreli K. Ödemesi', garantivillam: 'Temizlik Ücreti').
    //   remaining_label:           konaklamadan kalan (kayitlar.kalan) satırının adı. Boş: 'Villaya Girişte Ödenecek Tutar'.
    //   entry_total_label:         verilirse opsiyon mailine bu adla "kalan + ek ücretler" toplam satırı eklenir, onay
    //                              mailinde 'Kalan Tutar' yerine bu ad yazılır. villaciniz: 'Konaklamadan Kalan' /
    //                              'Girişte Ödenecek Toplam (hasar depozitosu hariç)'.
    //   heated_pool:               ısıtmalı havuz satırının adı ve biçimi (format = true: panel doviz_cevir_format,
    //                              "1.500 TL"). Kolonlar reservation_extras.pool'dan okunur (flag_column yoksa tutar
    //                              boş/0 değilse yazılır). garantivillam: ['label' => 'Havuz Isıtma Ücreti', 'format' => true]
    'reservation_mail' => [
        'bank_html_style' => 'modern',
        'active_bank_accounts_only' => false,
        'relative_url_base' => '',
        'signature_url' => '',
        'link_params' => 'auth_key',
        'payment_row_badges' => true,
        'cleaning_label' => 'Kısa Süreli K. Ödemesi',
        'remaining_label' => '',
        'entry_total_label' => '',
        'heated_pool' => ['label' => 'Isıtmalı Havuz Ücreti', 'format' => false],
    ],

    // Rezervasyon detayindaki POS secimi (GET /virtual-pos). Yapi rezervasyona gore secilir:
    // kayitlar.isNewSite = 1 (React site) -> new_site, digerleri -> legacy. Her panel farkli oldugu icin
    // legacy kismi app.local.php icinde siteye gore ayarlanir.
    //   options:         sabit liste [id => 'Ad']; doluysa options_query calismaz.
    //   options_query:   ilk iki kolon (ya da id/name alias'lari) id ve ad olarak okunur.
    //   selected_column: kayitlar'da secili POS'un kolonu ('' = secili yok).
    //   iyzico_column:   kayitlar'daki Iyzico Aktif/Pasif kolonu ('' = gosterilmez).
    // hidden_ids_by_site: rezervasyonda secili degilse listelenmeyen POS id'leri (panel: site 3 -> 1, 2, 3).
    // editable_statuses:  POS'un degistirilebildigi dolu.durum kodlari; 3 + kart odemesi kilitli gosterilir.
    'reservation_pos' => [
        'new_site' => [
            'options' => [],
            'options_query' => 'SELECT Id AS id, Name AS name FROM Finance.VirtualPos ORDER BY Id',
            'selected_column' => 'VirtualPosId',
            'iyzico_column' => '',
        ],
        'legacy' => [
            'options' => [],
            'options_query' => 'SELECT Id AS id, Name AS name FROM Finance.VirtualPos ORDER BY Id',
            'selected_column' => 'VirtualPosId',
            'iyzico_column' => 'iyzico_odeme',
        ],
        'hidden_ids_by_site' => [
            3 => [1, 2, 3],
        ],
        'editable_statuses' => [0, 1, 2, 6],
    ],

    // Rezervasyon ek ücretleri (reservationdetail -> ekUcretler). Kolon/tablo adları panelden panele farklı;
    // farklı panelde app.local.php içinde sadece değişen anahtarlar yazılır (controller varsayılanlarla derin birleştirir).
    //   enabled: 'auto' (kolon/tablo varsa açık) | true | false (panelde yok, gösterilmez)
    //   *_column: kayitlar tablosundaki kolon adı
    //   pool.flag_column: '' ise ayrı "isteniyor" kolonu yok; tutar 0'dan büyükse isteniyor sayılır, istenmezse 0 yazılır.
    //   pool.amount_format: 'money' ("1.500 TL", varsayılan) | 'number' (düz sayı). Kolon sayısal tipteyse her zaman sayı.
    //                     garantivillam: 'pool' => ['flag_column' => '', 'amount_column' => 'isitma', 'amount_format' => 'number']
    //   extra_payments.sources: sırayla denenen tablo/view'lar; ilk bulunan kullanılır.
    //   extra_payments.columns: kaynak kolon adları (id, title, type 0 gecelik/1 konaklama boyu, night, amount, total, symbol)
    'reservation_extras' => [
        'cleaning' => ['enabled' => 'auto', 'amount_column' => 'temizlik'],
        'electricity' => ['enabled' => 'auto', 'amount_column' => 'elektrik'],
        'pool' => ['enabled' => 'auto', 'flag_column' => 'isitmaliHavuzBool', 'amount_column' => 'isitmaliHavuz'],
        'extra_payments' => [
            'enabled' => 'auto',
            'sources' => ['Reservation.vw_ReservationExtraPayments', 'Reservation.ReservationExtraPayments'],
            'reservation_column' => 'ReservationId',
            'columns' => [
                'id' => 'PaymentId',
                'title' => 'Title',
                'type' => 'Type',
                'night' => 'Night',
                'amount' => 'Amount',
                'total' => 'TotalAmount',
                'symbol' => 'Symbol',
                'currency' => 'CurrencyCode',
            ],
        ],
        // Eski sistem: kayitlar.ekucretler = "başlık;/tutar&&başlık;/tutar" (salt okunur).
        'legacy' => ['enabled' => 'auto', 'column' => 'ekucretler', 'item_separator' => '&&', 'field_separator' => ';/'],
    ],

    // Rezervasyon indirimi (reservationdetail -> indirim). Kolon adları panelden panele farklıysa app.local.php'de
    // sadece değişen anahtar yazılır (controller varsayılanlarla derin birleştirir).
    'reservation_discount' => [
        'old_price_column' => 'eskifiyat',          // indirimsiz fiyat
        'total_column' => 'toplam_tutar',           // indirimli fiyat
        'promo_column' => 'promotionCode',
        'owner_column' => 'indirimevsahibi',        // 1: indirimi ev sahibi karşılar, 0: site sahibi
        // Ortak model (docs/devir/ortak-model.md, Support\ReservationDiscountModel): indirimi kim karşıladı = iki tutar
        // (firma / villa sahibi). Kolon yoksa sadece owner_column bayrağı yazılır. Hakediş kolonları varsa (ovillam) onlar da.
        'split_columns' => [
            'site' => 'sitesahibi_indirimi',        // firmanın karşıladığı indirim (setup tüm sitelere ekler)
            'owner' => 'evsahibi_indirimi',         // villa sahibinin karşıladığı indirim
            'firm_payout' => 'evsahibi_hakedis',    // firma hakedişi = liste × komisyon% − firma indirimi
            'owner_payable' => 'evsahibi_odenecek', // ev sahibine ödenecek = ön ödeme − firma hakedişi
        ],
        // Komisyon tabanı: 'gross' (varsayılan) komisyon indirimsiz liste fiyatından. 'net' (kayakoyvillas): ev sahibi
        // indirimi önce liste fiyatından düşer, komisyon kalandan alınır; acente indirimi komisyondan düşer. Ekranda
        // kutular "Ev sahibi indirimi" / "Acente indirimi" olur; kayıt (sitesahibi_indirimi / evsahibi_indirimi,
        // kayitlar_odeme) ortak modelle aynı: firma = ev sahibi ind. × KO% + acente ind. Tutar kolonları gerekir.
        'owner_discount_commission_base' => 'gross',
        'commission_column' => 'kazancorani',
        'villa_commission_column' => 'kazancorani', // rezervasyonda oran yoksa villanın (homes, site sonekli) oranı
        'villa_down_payment_column' => 'depozito',  // villanın ön ödeme oranı (homes; site_field_suffixes.depozito)
        'promo_table' => 'promotionCodes',
        'promo_columns' => [
            'code' => 'code', 'value' => 'value', 'is_price' => 'isPrice',
            'stock' => 'stock', 'start' => 'startDate', 'end' => 'endDate',
        ],
    ],

    // Calculate endpoint parametre adlari ve kabul edilen tarih formatlari.
    // Eski sitelerde app.local.php icinde sadece bu alanlari override ederek
    // ProductId/checkin/checkout veya 17.09.2026, 2026-09-17 gibi varyasyonlar desteklenir.
    'calculate_param_names' => [
        'entity_id' => ['EntityId', 'id', 'ProductId'],
        'start' => ['start', 'searchdate1', 'checkin', 'date1'],
        'end' => ['end', 'searchdate2', 'checkout', 'date2'],
        'adult' => ['adult', 'adults', 'yetiskin'],
        'child' => ['child', 'children', 'cocuk'],
        'baby' => ['baby', 'babies', 'infant', 'bebek'],
    ],
    'calculate_date_formats' => [
        'Y-m-d',
        'Y.m.d',
        'd.m.Y',
        'd-m-Y',
        'm/d/Y',
    ],
    'calculate_reservation_url' => [
        'path' => '/rezervasyon',
        'params' => [
            'entity_id' => 'id',
            'start' => 'reservationdate1',
            'end' => 'reservationdate2',
            'adult' => 'adult',
            'child' => 'child',
            'baby' => 'baby',
            'pool_fee' => 'buyPool',
        ],
        // Ornekler: Y-m-d => 2026-09-17, Y.m.d => 2026.09.17,
        // d-m-Y => 17-09-2026, d.m.Y => 17.09.2026
        'date_format' => 'd.m.Y',
    ],

    // Link olusturma endpoint'inin redirectTo query parametreleri.
    // Sayfa yolu links_search_page_query ile DB'den gelir; burada path yoktur.
    'links_reservation_url' => [
        'params' => [
            'entity_id' => 'ids',
            'start' => 'start',
            'end' => 'end',
        ],
        'date_format' => 'd-m-y',
    ],
    'links_site_domain_queries' => [
        2 => 'SELECT TOP 1 domain FROM genel_s2',
    ],

    // HTML'i PNG/JPG image'a cevirmek icin wkhtmltoimage binary yolu.
    // Sunucuya gore app.local.php icinde override edilmelidir.
    // Proje ici Windows: backend-api/bin/wkhtmltoimage.exe
    // Proje ici Linux: backend-api/bin/wkhtmltoimage
    // Ornek Windows: C:/Program Files/wkhtmltopdf/bin/wkhtmltoimage.exe
    // Ornek Linux: /usr/bin/wkhtmltoimage
    'html_to_image_binary' => '',

    // Siteye gore kolon suffix'i. app.local.php icinde projeye gore override edilebilir.
    'site_column_suffixes' => [
        1 => '',
        2 => '_s2',
        3 => '_s3',
    ],

    // Tekil kolonlar genel suffix'ten farkliysa burada override edilebilir.
    // Ornek: [2 => ['doviz' => '', 'kur' => '_s2']]
    // [2 => ['aktif' => '']]: 2. site de ana homes.aktif kolonunu kullanir (ilan listesinde tek ortak aktif/pasif dugmesi).
    // Ayar yoksa aktif_s2 kolonu varsa ayri, yoksa ortak sayilir. Config ekranindan degistirilebilir.
    'site_field_suffixes' => [
        3 => [
            'depozito' => '',
        ],
    ],

    // true ise fiyat/sezon/indirim/son dakika hesaplari her site icin site=1 uzerinden yapilir.
    // false ise hesaplama istekte gelen site id ile yapilir.
    'calculate_prices_same_across_sites' => true,

    // true ise sezonlar.isitmaFiyat haftalik kabul edilir ve gunluk hesap icin 7'ye bolunur.
    // false ise sezonlar.isitmaFiyat gunluk fiyat kabul edilir.
    'calculate_heating_price_is_weekly' => false,

    // Hafta sonu fiyatlari (dbo.haftasonu): sadece sitenin kendi fiyat fonksiyonu bu tabloyu kullaniyorsa true
    // (orn. garantivillam: Fn_yenifiyathesapla_tablo). Tablo baska sitelerin DB'sinde de bulunabilir ama kullanilmaz;
    // false iken ilan ekraninda bolum gorunmez, hesaplamada uygulanmaz, endpoint yazmaz. Tablo yoksa true da etkisiz.
    'homes_weekend_prices' => false,

    // Ilan sezonlarinda isitma alanlari (eski panel doldur.asp sezon listesi "Isitma" / "I.Pasif"):
    //   homes_season_heating     sezonlar.isitmaFiyat (isitma fiyati)
    //   homes_season_heating_off sezonlar.isitmaHizmetDisi (isitma pasif / hizmet disi)
    // Kolon DB'de olsa da site kullanmiyor olabilir; varsayilan kapali, kullanan sitede (orn. villavillam) acilir.
    // Kapaliyken alan ilan ekraninda gorunmez ve kaydedilmez. Acik olsa da kolon yoksa etkisiz.
    // Fiyat hesaplamasi (calculate) bu ayarlara bakmaz; kolon varsa eskisi gibi okur.
    // homes_season_heating kapaliyken ilan detayi isitma fiyatini gondermez: Ek Ucretler'de sezonlardaki havuz
    // isitma satirlari listelenmez (Ek Ucretler'den isitma kaydi ise kolon varsa sezona yine yazilir).
    // Ek Ucretler'den eklenen isitma sezona her zaman aktif (isitmaHizmetDisi = 0) yazilir.
    'homes_season_heating' => false,
    'homes_season_heating_off' => false,

    // Homes endpoint'inde siteye gore URL/foto domain'i.
    // Sorgu ilk satirda "domain" alias'i dondurmelidir.
    'homes_site_domain_queries' => [
        2 => 'SELECT TOP 1 domain FROM genel_s2',
    ],

    // IP beyaz liste. Boş bırakılırsa IP kontrolü KAPALI olur.
    'allowed_ips' => [
        '31.210.157.219', // natsisa
        '78.189.74.10',
        '37.247.103.149'// natsisa
    ],


    // Bearer token doğrulaması açık mı? Test için false yapabilirsin.
    'auth_enabled' => true,

    // Auth GEREKTİRMEYEN kaynaklar (ilk yol segmenti). tokens = token üretimi,
    // update = otomatik güncelleme (kendi "deploy_secret" ile korunur),
    // version = kurulu sürümü gösterir (salt okunur, sır istemez).
    'public_resources' => ['tokens', 'update', 'version'],

    // Panelden app.local.php icine yazilabilecek site-ozel ayarlar.
    // deploy_secret, github_token ve DB bilgileri bilerek burada yok.
    'editable_local_settings' => [
        'homes_two_cover_images' => 'bool',
        'homes_management_use_showcase_column' => 'bool',
        'homes_management_use_favorite_column' => 'bool',
        'homes_management_use_opportunity_column' => 'bool',
        'homes_management_use_villa_of_month_column' => 'bool',
        'homes_management_use_villa_of_day_column' => 'bool',
        'homes_save_incomplete' => 'bool',
        'homes_notify_person' => 'bool',
        'homes_search_capacity_at_least' => 'bool',
        'links_expiry_enabled' => 'bool',
        'homes_search_simple_order' => 'bool',
        'homes_meta_title_min_length' => 'int',
        'homes_kategori_comma_space' => 'bool',
        'html_cache_clear' => 'bool',
        'html_cache_root' => 'string',
        'homes_title_use_code' => 'bool',
        'homes_fake_discount' => 'bool',
        'homes_featured_features' => 'bool',
        'homes_gone_redirect' => 'bool',
        'homes_whatsapp_rez_takip' => 'bool',
        'homes_real_name_orj_ad' => 'bool',
        'homes_site_name_orj_ad' => 'bool',
        'homes_orj_ad_reference_link' => 'bool',
        'homes_belge_no_homes' => 'bool',
        'homes_extra_fields' => 'array',
        'homes_code' => 'array',
        'homes_empty_seasons' => 'array',
        'homes_image_property_urls' => 'bool',
        'destinations_image_upload' => 'bool',
        'destinations_short_description' => 'bool',
        'categories_icon_upload' => 'bool',
        'seo_meta_keywords' => 'bool',
        'blog_scheduling' => 'bool',
        'faq_management' => 'bool',
        'public_holidays' => 'bool',
        'promotion_code_homes' => 'bool',
        'home_payment_settings' => 'bool',
        'homes_discount_type' => 'bool',
        'homes_discount_types' => 'array',
        'guest_movements_home_id_column' => 'bool',
        'guest_movements_use_caretaker_owner_fallback' => 'bool',
        'guest_movements_google_review_url' => 'string',
        'links_search_page_url' => 'string',
        'site_search_url' => 'array',
        'site_search_params' => 'array',
        'reservation_filters_use_acenta_users' => 'bool',
        'reservation_filters_use_status_log' => 'bool',
        'reservations_assignee_is_owner' => 'bool',
        'reservation_detail_use_islem_kaydi' => 'bool',
        'calculate_param_names' => 'array',
        'calculate_date_formats' => 'array',
        'calculate_reservation_url' => 'array',
        'links_reservation_url' => 'array',
        'site_column_suffixes' => 'array',
        'site_field_suffixes' => 'array',
        'site_languages' => 'array',
        'calculate_prices_same_across_sites' => 'bool',
        'calculate_heating_price_is_weekly' => 'bool',
        'homes_weekend_prices' => 'bool',
        'homes_season_heating' => 'bool',
        'homes_season_heating_off' => 'bool',
        'reservation_pos' => 'array',
        'reservation_extras' => 'array',
        'reservation_discount' => 'array',
        'reservation_mail' => 'array',
        'gavel_duration_column' => 'string',
        'homes_search_include_zero_price' => 'bool',
        'btrans_property_code_prefix' => 'string',
        'btrans_sanal_pos_filter' => 'bool',
    ],

    // DB bilgileri ($config['db']) ve Domain sabitinin geldiaği,
    // repo dışındaki config dosyasının yolu (backend-api/../api/config.php).
    'external_config_path' => dirname(__DIR__, 2) . '/api/config.php',

    // ── Otomatik güncelleme (backend-api/update) ────────────────────────────
    // Sır değildir, repoda kalabilir. Sırlar (deploy_secret, github_token)
    // config/app.local.php dosyasından gelir (bkz. app.local.php.example).
    'github_owner'  => 'boceksoft',
    'github_repo'   => 'bocek-panel-php-api',
    'github_branch' => 'main',

    // İndirilen zip'in geçici olarak açıldığı, YAZILABİLİR bir klasör.
    // Site yapısı farklıysa (örn. uploads/ başka bir subdomain'in altındaysa)
    // config/app.local.php içinde override et — her sitede değişebilir,
    // bu yüzden burada sadece en yaygın düzen için bir VARSAYILAN var.
    'git_temp_dir' => dirname(__DIR__, 2) . '/uploads/git-temp',
];
