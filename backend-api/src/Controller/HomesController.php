<?php


declare(strict_types=1);

namespace App\Controller;

use DateTime;
use PDO;
use App\Support\HomesExtraFields;
use App\Support\Uploads;

/*
 * Villa arama kaynağı (villaAra.asp dönüşümü).
 *   GET /backend-api/homes?site=1&start=2026-07-01&end=2026-07-14&kisi=6&...
 * (Eski get-homes.php taşınmış hâli.)
 *
 * NOT: Eski koddaki çok-dilli $SITES tablo son eki ($dbt) burada '' (varsayılan site)
 * kabul edilir. Çok siteli/çok dilli sürüm gerekiyorsa $SITES dış config'ten bağlanmalı.
 */
final class HomesController extends Controller
{
    /** Listede gosterilen fiyatin (konaklama + temizlik ucreti) TL karsiligi; fiyata gore siralamada kullanilir. */
    private const PRICE_SORT_SQL = '((fiyatlar_num.sqfiyat + ISNULL(cleaning_fee.val, 0)) * rate_num.rate)';

    /**
     * @Get
     * @query site int Site kimliği
     * @query start string Giriş tarihi (Y-m-d / d.m.Y). Tarih yoksa fiyat en düşük sezon fiyatıdır; mimicFrontend=1 ise bitmiş sezonlar hariç
     * @query end string Çıkış tarihi
     * @query kisi int Kişi sayısı (ASP kapasite aralığı filtresi)
     * @query tip string Tip kimlik(ler)i (virgüllü ya da tekrarlı)
     * @query bolge string Bölge kimlik(ler)i
     * @query ozellik string Özellik kimlik(ler)i
     * @query havuzisitma string Havuz ısıtma filtresi (1/var/true: ısıtmalı, 0/yok/false: ısıtmasız, boş/all: hepsi)
     * @query villaadi string Villa adı / orijinal ad / ev kodu / gavel belge no araması
     * @query ozelliste int Sadece bu ozel listeye (CustomListHomes.ListId) eklenmis villalar
     * @query sadecebizde int 1: sadece homes.sadece_bizde = 1 villalar (Config'de Sadece Bizde secili ise)
     * @query pasifler int 1: aktif olmayan villalar da gelir, 2: sadece aktif olmayanlar (sadece Ozel Listeler villa ekrani)
     * @query indirim int 1: secilen tarihlerde indirimi olan villalar (sitede gosterilen indirimler)
     * @query mimicFrontend int 1: frontend kurallarını (gavel, izin süresi, min. gece kontrolü, alt bölge & alt kategori açılımı, havuz ısıtma & doluluk isAvailable kontrolü) uygular
     * @query availability string mimicFrontend=1 için müsaitlik filtresi (available: sadece müsait villalar, notavailable: sadece dolu villalar, boş/all: her ikisi)
     * @query order_by int Sıralama (0/7: özel sıralama / siralama ASC, 1: id ASC, 2: id DESC, 3: fiyat ASC, 4: fiyat DESC, 5: kişi ASC, 6: kişi DESC)
     * @query page int Sayfa
     * @query per_page int Sayfa başına kayıt
     */
    public function index(): void
    {
        $pdo = $this->db->pdo();
        $now = new DateTime();

        $siteId = $this->siteId();
        $dbt = $this->siteSuffix($siteId);

        $startRaw = $this->p('start') !== '' ? $this->p('start') : $this->p('searchdate1');
        $endRaw   = $this->p('end') !== '' ? $this->p('end') : $this->p('searchdate2');
        $hasDate  = ($startRaw !== '' || $endRaw !== '');

        $tarih1 = $this->parseDate($startRaw);
        $tarih2 = $this->parseDate($endRaw);
        if ($hasDate) {
            if ($tarih1 === null) {
                $tarih1 = clone $now;
            }
            if ($tarih2 === null) {
                $tarih2 = clone $tarih1;
                $tarih2->modify('+7 days');
            }
        }

        $netTarih = $this->p('netTarih', '1');
        $season   = $this->pInt('season', (int) $now->format('n'));

        if ($hasDate && $netTarih === '0') {
            $year   = (int) $now->format('Y');
            $tarih1 = new DateTime("{$year}-{$season}-01");
            $tarih2 = clone $tarih1;
            $tarih2->modify('last day of this month');
        }

        $t1  = $this->d104($tarih1);
        $t2  = $this->d104($tarih2);
        $gun = ($tarih1 && $tarih2) ? (int) $tarih1->diff($tarih2)->days : 0;

        $nd1 = $nd2 = '';
        if ($tarih1 && $tarih2) {
            $nd1Clone = clone $tarih1;
            $nd1Clone->modify('+1 day');
            $nd2Clone = clone $tarih2;
            $nd2Clone->modify('-1 day');
            $nd1 = $this->dISO($nd1Clone);
            $nd2 = $this->dISO($nd2Clone);
        }

        $min       = $this->pInt('min', 0);
        $max       = $this->pInt('max', 0);
        $priceType = $this->pInt('priceType', 0);

        // Döviz + kur
        $dovizRaw = $this->p('doviz');
        $eskiKur  = $this->p('kur');
        if ($eskiKur !== '') {
            if ($eskiKur === '1' || $eskiKur === '0') {
                $dovizRaw = 'tl';
            } elseif ($eskiKur === '2') {
                $dovizRaw = 'dolar';
            } elseif ($eskiKur === '3') {
                $dovizRaw = 'euro';
            } elseif ($eskiKur === '4' || $eskiKur === '5') {
                $dovizRaw = 'pound';
            }
        }
        $doviz = in_array($dovizRaw, ['tl', 'dolar', 'euro', 'pound'], true) ? $dovizRaw : 'tl';

        // Kur kaynagi: fiyat hesaplama (CalculateController) ile ayni -> Finance.RateDetail (son RateId, hedef: varsayilan
        // para birimi / TL). Eski `rate` tablosu guncellenmedigi icin yalnizca Finance'ta kur yoksa yedek olarak kullanilir.
        [$finRateId, $finCurrencyId] = $this->financeRate($pdo);

        $hedefKur = 1.0;
        $hedefKurFinance = $doviz !== 'tl' ? $this->financeBuy($pdo, $finRateId, $finCurrencyId, $doviz) : 0.0;
        if ($hedefKurFinance > 0) {
            $hedefKur = $hedefKurFinance;
        } elseif ($doviz !== 'tl') {
            try {
                $rateStmt = $pdo->prepare('SELECT rate FROM rate WHERE CurrencyName = ?');
                $rateStmt->execute([$doviz]);
                $rateRow = $rateStmt->fetch();
                if ($rateRow && (float) $rateRow['rate'] > 0) {
                    $hedefKur = (float) $rateRow['rate'];
                }
            } catch (\PDOException $e) {
                // kur bulunamazsa 1.0 kalır
            }
        }

        // Fiyat aralığı (ASP birebir): hazır aralıklar da min/max gibi seçilen dövizdedir, TL'ye çevrilir
        // (ASP: doviz_cevir(min, doviz, "tl")).
        if ($priceType === 1) {
            $min = 1;
            $max = 20000;
        } elseif ($priceType === 2) {
            $min = 20000;
            $max = 50000;
        } elseif ($priceType === 3) {
            $min = 50000;
            $max = 100000;
        }
        $minTL = (int) round($min * $hedefKur);
        $maxTL = (int) round($max * $hedefKur);

        $kisi = $this->pInt('kisi', 0);
        $tipx = $this->multiQuery('tip');
        if ($tipx === '') {
            $tipx = $this->p('tip');
        }

        $tip2     = $this->p('tip2', '1');
        $bolge    = $this->multiQuery('bolge');
        if ($bolge === '') {
            $bolge = $this->p('bolge');
        }
        $ozellik  = $this->p('ozellik');
        $villaadi = $this->p('villaadi');
        $orderBy  = $this->pInt('order_by', 0);

        $gKuraliParam = $this->p('gavelkurali');
        if ($gKuraliParam === '') {
            $gKuraliParam = '1';
        }
        // Katalog detayli filtre: belge durumu (asagida) ve sadece fiyati olan villalar.
        $belgeDurumu = $this->p('belgeDurumu');
        $sadeceFiyatli = $this->p('sadeceFiyatli') === '1';

        $takvimKuraliReq = $this->p('takvimkurali');
        $geceRaw    = $this->p('gece', '');
        $kisasureli = ($this->p('kisasureli') === '1') || (is_numeric($geceRaw) && (int) $geceRaw > 0);
        $geceSql    = $geceRaw !== '' ? ($this->safeIntList($geceRaw) ?: '2,3,4,5,6') : '2,3,4,5,6';

        $page    = max(1, $this->pInt('page', 1));
        $perPage = max(1, $this->pInt('per_page', 50));
        $offset  = ($page - 1) * $perPage;

        $mimicFrontend = ($this->p('mimicFrontend') === '1' || strtolower($this->p('mimicFrontend')) === 'true');

        // Dinamik SQL parçaları
        [$takvimSelect, $takvimCross, $takvimWhere] = $this->takvimParts($hasDate, $takvimKuraliReq, $gun, $t1, $t2, $mimicFrontend, $kisasureli);
        $dsql2       = $this->fiyatParcasi($hasDate, $netTarih, $kisasureli, $siteId, $t1, $t2, $sadeceFiyatli, $mimicFrontend);
        [$ksqlx, $ksql] = $this->kisasureliParts($hasDate, $kisasureli, $geceSql);
        $nettarihSql = $this->nettarihParcasi($hasDate, $netTarih, $minTL, $maxTL, $season, (int) $now->format('Y'), $siteId);

        // pasifler=1: aktif olmayan villalar da gelir; pasifler=2: sadece aktif olmayanlar.
        // Sadece Ozel Listeler villa ekrani gonderir; Teklif vb. etkilenmez (varsayilan: sadece aktifler).
        $includeInactive = in_array($this->p('pasifler'), ['1', '2'], true);
        $onlyInactive = $this->p('pasifler') === '2';

        $inDate = $tarih1 ? $tarih1->format('Y-m-d') : '';
        $outDate = $tarih2 ? $tarih2->format('Y-m-d') : '';

        $availabilityRaw = strtolower(trim($this->p('availability', $this->p('musaitlik', ''))));
        $availabilityFilter = '';
        if (in_array($availabilityRaw, ['available', 'musait', '1', 'true', 'yes'], true)) {
            $availabilityFilter = 'available';
        } elseif (in_array($availabilityRaw, ['notavailable', 'not_available', 'not-available', 'unavailable', 'dolu', '0', 'false', 'no'], true)) {
            $availabilityFilter = 'notavailable';
        }

        $availabilitySelect = '';
        $isOccupiedCondition = '';
        if ($mimicFrontend) {
            if ($hasDate && $inDate !== '' && $outDate !== '' && !$kisasureli) {
                $doluDate1 = "COALESCE(TRY_CONVERT(date, dolu.tarih, 104), TRY_CONVERT(date, dolu.tarih, 23), TRY_CONVERT(date, dolu.tarih, 103), TRY_CONVERT(date, dolu.tarih))";
                $doluDate2 = "COALESCE(TRY_CONVERT(date, dolu.tarih2, 104), TRY_CONVERT(date, dolu.tarih2, 23), TRY_CONVERT(date, dolu.tarih2, 103), TRY_CONVERT(date, dolu.tarih))";

                $fakeCheck = '';
                try {
                    $hasDoluFake = (int) $pdo->query("SELECT CASE WHEN OBJECT_ID('dbo.dolu_fake') IS NULL THEN 0 ELSE 1 END")->fetchColumn() === 1;
                    if ($hasDoluFake) {
                        $dfDate1 = "COALESCE(TRY_CONVERT(date, df.tarih, 104), TRY_CONVERT(date, df.tarih, 23), TRY_CONVERT(date, df.tarih, 103), TRY_CONVERT(date, df.tarih))";
                        $dfDate2 = "COALESCE(TRY_CONVERT(date, df.tarih2, 104), TRY_CONVERT(date, df.tarih2, 23), TRY_CONVERT(date, df.tarih2, 103), TRY_CONVERT(date, df.tarih))";
                        $fakeCheck = " OR EXISTS (
                            SELECT 1 FROM dolu_fake df
                            WHERE df.emlak = h.id
                              AND df.durum = 3
                              AND {$dfDate1} < CONVERT(date, '{$outDate}', 23)
                              AND {$dfDate2} > CONVERT(date, '{$inDate}', 23)
                        )";
                    }
                } catch (\Throwable $e) {
                }

                $isOccupiedCondition = "(EXISTS (
                    SELECT 1 FROM dolu
                    WHERE dolu.emlak = h.id
                      AND dolu.durum IN (1, 3)
                      AND {$doluDate1} < CONVERT(date, '{$outDate}', 23)
                      AND {$doluDate2} > CONVERT(date, '{$inDate}', 23)
                ){$fakeCheck})";

                $availabilitySelect = "(CASE WHEN {$isOccupiedCondition} THEN 0 ELSE 1 END) AS is_available_flag, ";
            } else {
                $availabilitySelect = "1 AS is_available_flag, ";
            }
        }

        $evkoduSelect = $this->homesHasColumn($pdo, 'evkodu')
            ? "LTRIM(RTRIM(ISNULL(CONVERT(nvarchar(255), h.evkodu), N''))) AS evkodu, "
            : "N'' AS evkodu, ";

        // Hasar depozitosu: homes.hasar{site soneki} (yoksa homes.hasar); villanin dovizinde girilir, fiyat gibi
        // secilen dovize cevrilir (CalculateController damage_deposit ile ayni kaynak).
        $hasarColumn = ($dbt !== '' && $this->homesHasColumn($pdo, 'hasar' . $dbt)) ? 'hasar' . $dbt : 'hasar';
        $hasarExpr = $this->homesHasColumn($pdo, $hasarColumn)
            ? "ISNULL(TRY_CONVERT(decimal(18, 2), NULLIF(CONVERT(varchar(64), h.[{$hasarColumn}]), '')), 0)"
            : null;

        // Temizlik ucreti ve hasar depozitosunun dovizi: site (api Price.php) ve eski panel (villaAra.asp) gibi
        // homes.ekstra_doviz{site soneki} (yoksa homes.ekstra_doviz); bos ise villanin dovizi. Kolon hic yoksa
        // eski davranis (villanin dovizi) aynen kalir.
        $extraCurrencyColumn = ($dbt !== '' && $this->homesHasColumn($pdo, 'ekstra_doviz' . $dbt))
            ? 'ekstra_doviz' . $dbt
            : ($this->homesHasColumn($pdo, 'ekstra_doviz') ? 'ekstra_doviz' : null);
        $extraCurrencySql = $extraCurrencyColumn !== null
            ? "ISNULL(NULLIF(LOWER(LTRIM(RTRIM(CONVERT(nvarchar(50), h.[{$extraCurrencyColumn}])))), N''), h.doviz)"
            : null;

        $sql = $this->buildSql(compact(
            'dbt', 'doviz', 'takvimSelect', 'hedefKur', 'ksqlx', 'ksql', 'nettarihSql',
            'takvimCross', 'hasDate', 't1', 't2', 'dsql2', 'takvimWhere', 'includeInactive', 'onlyInactive',
            'gun', 'kisasureli', 'mimicFrontend', 'availabilitySelect', 'evkoduSelect', 'finRateId', 'finCurrencyId', 'hasarExpr',
            'extraCurrencySql'
        ));

        // Dinamik WHERE
        $params = [];
        if ($mimicFrontend) {
            $genel = $this->genelSettings($pdo, $siteId, $dbt);
            $listingOpt = $genel['gavellistingoption'] ?? null;
            $explodeOpt = $genel['gavelexplodeoption'] ?? null;
            $explodeDate = trim((string) ($genel['gavelexplodedate'] ?? ''));

            if ($listingOpt === 0 || $listingOpt === '0' || $listingOpt === false || strtolower((string) $listingOpt) === 'false') {
                $sql .= ' AND ISNULL(kanun.gavel, 0) = 0 ';
            }

            if ($explodeOpt === 0 || $explodeOpt === '0' || $explodeOpt === false || strtolower((string) $explodeOpt) === 'false') {
                $durationExpr = 'ISNULL(' . $this->gavelDurationSql('kanun') . ', 1)';
                $explodeDateObj = $this->parseDate($explodeDate);
                if ($explodeDateObj !== null) {
                    $safeExplodeDate = $explodeDateObj->format('Y-m-d');
                    if ($hasDate) {
                        $dateExpr = $kisasureli ? 'CONVERT(date, kisasureli.tarih)' : "CONVERT(date, '{$t1}', 104)";
                        $sql .= " AND ({$durationExpr} IN (0, 1) OR ({$durationExpr} = 2 AND {$dateExpr} <= '{$safeExplodeDate}'))";
                    } else {
                        $sql .= " AND ({$durationExpr} IN (0, 1) OR ({$durationExpr} = 2 AND CONVERT(date, '{$safeExplodeDate}') >= CONVERT(date, GETDATE())))";
                    }
                } else {
                    $sql .= " AND {$durationExpr} IN (0, 1)";
                }
            }
        } elseif ($belgeDurumu === '' && $gKuraliParam === '1') {
            $sql .= ' AND ISNULL(kanun.gavel, 0) = 0 ';
        }

        // Katalog detayli filtre "Belge Durumu" (FiltersController gavel_rules): belge no dolu ve belge pasif degil = belgeli.
        //   1: sureli belgeli, 2: suresiz belgeli, 3: belgesiz (belge no yok / belge pasif),
        //   4: satisa kapali sureli, 5: satisa kapali suresiz (belge pasif, kanun.gavel = 1; eski panel
        //   gavelkurali=2 + belgesuresi gibi belge no sart degil). 0 veya bos: filtre yok.
        // gavelkurali'den ayri: onu gondermeyen ekranlarin varsayilani (gavelkurali=1) degismez.
        if ($belgeDurumu === '4' || $belgeDurumu === '5') {
            $duration = $belgeDurumu === '4' ? 2 : 1;
            $sql .= ' AND kanun.homeId IS NOT NULL AND ISNULL(kanun.gavel, 0) = 1 AND ' . $this->gavelDurationSql('kanun') . " = {$duration}";
        } elseif ($belgeDurumu === '1' || $belgeDurumu === '2' || $belgeDurumu === '3') {
            $hasDocument = "(kanun.homeId IS NOT NULL AND LTRIM(RTRIM(ISNULL(CONVERT(nvarchar(255), kanun.gavelBelgeNo), N''))) <> N'' AND ISNULL(kanun.gavel, 0) = 0)";
            if ($belgeDurumu === '3') {
                $sql .= " AND NOT {$hasDocument}";
            } else {
                // Sure tipi: 2 sureli, 1 suresiz (gavelDurationSql ayardaki kolona gore cevirir).
                $duration = $belgeDurumu === '1' ? 2 : 1;
                $sql .= " AND {$hasDocument} AND ISNULL(" . $this->gavelDurationSql('kanun') . ", 1) = {$duration}";
            }
        }

        if ($hasDate && $netTarih !== '0') {
            if (!$kisasureli) {
                if ($inDate !== '' && $outDate !== '') {
                    $doluDate1 = "COALESCE(TRY_CONVERT(date, dolu.tarih, 104), TRY_CONVERT(date, dolu.tarih, 23), TRY_CONVERT(date, dolu.tarih, 103), TRY_CONVERT(date, dolu.tarih))";
                    $doluDate2 = "COALESCE(TRY_CONVERT(date, dolu.tarih2, 104), TRY_CONVERT(date, dolu.tarih2, 23), TRY_CONVERT(date, dolu.tarih2, 103), TRY_CONVERT(date, dolu.tarih2))";

                    // mimicFrontend=1 olduğunda dolu villalar elenmez; isAvailable=false olarak döner.
                    // Ancak availability=available|notavailable filtresi gönderilmişse filtre uygulanır.
                    if (!$mimicFrontend) {
                        $sql .= " AND NOT EXISTS (
                            SELECT 1 FROM dolu
                            WHERE dolu.emlak = h.id
                              AND dolu.durum = 3
                              AND {$doluDate1} < CONVERT(date, '{$outDate}', 23)
                              AND {$doluDate2} > CONVERT(date, '{$inDate}', 23)
                        )";
                    } elseif ($availabilityFilter === 'available') {
                        if ($isOccupiedCondition !== '') {
                            $sql .= " AND NOT {$isOccupiedCondition}";
                        }
                    } elseif ($availabilityFilter === 'notavailable') {
                        if ($isOccupiedCondition !== '') {
                            $sql .= " AND {$isOccupiedCondition}";
                        } else {
                            $sql .= " AND 1 = 2";
                        }
                    }
                }
            } else {
                $sql .= " AND (('{$nd2}' BETWEEN kisasureli.tarih AND kisasureli.tarih2)
                    OR ('{$nd1}' BETWEEN kisasureli.tarih AND kisasureli.tarih2)
                    OR (kisasureli.tarih BETWEEN '{$nd1}' AND '{$nd2}')
                    OR (kisasureli.tarih2 BETWEEN '{$nd1}' AND '{$nd2}'))";
            }
        } elseif ($mimicFrontend && $availabilityFilter === 'notavailable') {
            $sql .= " AND 1 = 2";
        }

        if ($maxTL > 0) {
            // ASP ile ayni: sadece konaklama fiyati (temizlik ucreti dahil degil) x kur.
            $sql .= " AND fiyatlar_num.sqfiyat * rate_num.rate BETWEEN {$minTL} AND {$maxTL}";
        }

        $orderByEk = '';
        if ($kisi > 0) {
            $orderByEk = ' h.kisi ASC, ';

            // Kişi filtresi: config homes_search_capacity_at_least açıksa kişi sayısını alan tüm villalar,
            // kapalıysa kişi sayısı aralığı (ASP ile aynı mantık).
            if (!empty($this->app['homes_search_capacity_at_least'])) {
                $sql .= " AND h.kisi >= {$kisi}";
            } elseif ($kisi === 1) {
                $sql .= " AND (h.kisi = 1 OR h.kisi = 2)";
            } elseif ($kisi % 2 === 0) {
                $kisiMax = $kisi + 2;
                $sql .= " AND h.kisi BETWEEN {$kisi} AND {$kisiMax}";
            } else {
                $kisiMin = $kisi - 1;
                $kisiMax = $kisi + 1;
                $sql .= " AND h.kisi BETWEEN {$kisiMin} AND {$kisiMax}";
            }
        }

        if ($tipx !== '' && $tipx !== '0') {
            $tipIds = array_filter(array_map('intval', explode(',', $tipx)), function ($v) {
                return $v > 0;
            });
            if ($tipIds) {
                if ($mimicFrontend) {
                    $categoryConditions = [];
                    foreach ($tipIds as $t) {
                        $expanded = $this->resolveDescendantIds($pdo, 'tip', [$t]);
                        $orClauses = array_map(function ($subT) {
                            return "(','+REPLACE(h.kategori,' ','')+',' LIKE '%,{$subT},%' OR h.emlak_tipi = {$subT})";
                        }, $expanded);
                        $categoryConditions[] = '(' . implode(' OR ', $orClauses) . ')';
                    }

                    if ($tip2 === '2') {
                        $sql .= ' AND (1=2 OR ' . implode(' OR ', $categoryConditions) . ')';
                    } else {
                        foreach ($categoryConditions as $cond) {
                            $sql .= ' AND ' . $cond;
                        }
                    }
                } else {
                    if ($tip2 === '2') {
                        $parts = array_map(function ($t) {
                            return "(','+REPLACE(h.kategori,' ','')+',' LIKE '%,{$t},%' OR h.emlak_tipi = {$t})";
                        }, $tipIds);
                        $sql .= ' AND (1=2 OR ' . implode(' OR ', $parts) . ')';
                    } else {
                        foreach ($tipIds as $t) {
                            $sql .= " AND (','+REPLACE(h.kategori,' ','')+',' LIKE '%,{$t},%' OR h.emlak_tipi = {$t})";
                        }
                    }
                }
            }
        }

        if ($bolge !== '' && $bolge !== '0') {
            $bolgeIds = array_filter(array_map('intval', explode(',', $bolge)), function ($v) {
                return $v > 0;
            });
            if ($bolgeIds) {
                // Bolge agaci her derinlikte olabilir (Antalya > Kas > Kalkan > ...): secilen bolgenin
                // tum alt bolgeleri cozulur, villa kendi bolgesiyle eslestirilir.
                $bolgeIds = $this->resolveDescendantIds($pdo, 'destinations', array_values($bolgeIds));
                $sql .= ' AND d2.id IN (' . implode(',', $bolgeIds) . ')';
            }
        }

        if ($ozellik !== '') {
            $ozellikIds = array_filter(array_map('intval', explode(',', $ozellik)), function ($v) {
                return $v > 0;
            });
            foreach ($ozellikIds as $oid) {
                $sql .= " AND '#'+REPLACE(h.ozellikler,' ','')+'#' LIKE '%#{$oid}#%'";
            }
        }

        if ($villaadi !== '') {
            $params[':villa_baslik'] = "%{$villaadi}%";
            $params[':villa_belge'] = "%{$villaadi}%";
            $searchParts = [
                'h.baslik LIKE :villa_baslik',
                'CONVERT(varchar(128), h.gavelBelgeNo) LIKE :villa_belge',
            ];
            if ($dbt !== '' && $this->homesHasColumn($pdo, 'baslik' . $dbt)) {
                $params[':villa_baslik_site'] = "%{$villaadi}%";
                $searchParts[] = "h.baslik{$dbt} LIKE :villa_baslik_site";
            }
            $villaadiNoSpace = preg_replace('/\s+/', '', $villaadi) ?? '';
            if ($this->homesHasColumn($pdo, 'evkodu')) {
                $params[':villa_evkodu'] = "%{$villaadi}%";
                $searchParts[] = 'CONVERT(nvarchar(255), h.evkodu) LIKE :villa_evkodu';
                if ($villaadiNoSpace !== '') {
                    $params[':villa_evkodu_nospace'] = "%{$villaadiNoSpace}%";
                    $searchParts[] = "REPLACE(REPLACE(REPLACE(REPLACE(CONVERT(nvarchar(255), h.evkodu), CHAR(9), ''), CHAR(10), ''), CHAR(13), ''), ' ', '') LIKE :villa_evkodu_nospace";
                }
            }
            foreach (['orj_ad', 'villaadi'] as $extraNameColumn) {
                if ($this->homesHasColumn($pdo, $extraNameColumn)) {
                    $param = ':villa_' . $extraNameColumn;
                    $params[$param] = "%{$villaadi}%";
                    $searchParts[] = "ISNULL(CONVERT(nvarchar(500), h.[{$extraNameColumn}]), N'') LIKE {$param}";
                }
            }
            $sql .= ' AND (' . implode(' OR ', $searchParts) . ')';
        }

        // Ozel liste ekraninda "Listedekileri getir": sadece o listeye (CustomListHomes) eklenmis villalar.
        $customListId = $this->pInt('ozelliste', 0);
        if ($customListId > 0) {
            $params[':ozelliste'] = $customListId;
            $sql .= ' AND EXISTS (SELECT 1 FROM CustomListHomes clh WHERE clh.ListId = :ozelliste AND clh.HomeId = h.id)';
        }

        // sadecebizde=1: sadece homes.sadece_bizde = 1 villalar; Config'de alan secili degilse yok sayilir.
        if ($this->p('sadecebizde') === '1' && HomesExtraFields::onlyUsEnabled($pdo, $this->app)) {
            $sql .= " AND (CASE WHEN LOWER(LTRIM(RTRIM(CONVERT(nvarchar(10), h.sadece_bizde)))) IN (N'1', N'true', N'evet') THEN 1 ELSE 0 END) = 1";
        }

        // Ozel liste ekrani (indirim=1): secilen tarihlerde sitede su an gosterilen bir indirimi olan villalar.
        // Tarih yoksa bitmemis herhangi bir indirim aranir. Eslesen indirim satirlara 'indirim' olarak eklenir.
        $discountOnly = $this->p('indirim') === '1';
        $discountParams = [':indirim_site' => $siteId];
        $discountWhere = 'ind.site = :indirim_site AND ind.oran > 0 AND GETDATE() BETWEEN ind.showDate1 AND ind.showDate2';
        if ($tarih1 && $tarih2) {
            $discountParams[':indirim_t1'] = $this->dISO($tarih1);
            $discountParams[':indirim_t2'] = $this->dISO($tarih2);
            $discountWhere .= ' AND ind.tarih1 < :indirim_t2 AND ind.tarih2 >= :indirim_t1';
        } else {
            $discountWhere .= ' AND ind.tarih2 >= CAST(GETDATE() AS date)';
        }
        if ($discountOnly) {
            $params += $discountParams;
            $sql .= ' AND EXISTS (SELECT 1 FROM indirimler ind WHERE ind.emlak = h.id AND ' . $discountWhere . ')';
        }

        // Havuz isitma filtresi (1/var/true: isitmali, 0/yok/false: isitmasiz, bos/all: hepsi)
        $poolHeatingRaw = $this->p('havuzisitma');
        if ($poolHeatingRaw === '') {
            $poolHeatingRaw = $this->p('pool_heating');
        }
        if ($poolHeatingRaw === '') {
            $poolHeatingRaw = $this->p('havuz_isitma');
        }
        if ($poolHeatingRaw === '') {
            $poolHeatingRaw = $this->p('isitmaliHavuz');
        }
        $poolHeatingVal = strtolower(trim($poolHeatingRaw));

        if (in_array($poolHeatingVal, ['1', 'true', 'var', 'yes', 'evet'], true)) {
            $sql .= ' AND (' . $this->poolHeatingExistsSql($pdo) . ')';
        } elseif (in_array($poolHeatingVal, ['0', 'false', 'yok', 'no', 'hayir'], true)) {
            $sql .= ' AND NOT (' . $this->poolHeatingExistsSql($pdo) . ')';
        }

        // ORDER BY + sayfalama
        $isFilterSelected = (
            $hasDate || $this->pInt('kisi') > 0 || $tipx !== '' ||
            $bolge !== '' || $this->p('ozellik') !== '' || $this->p('villaadi') !== '' ||
            $availabilityFilter !== '' ||
            in_array($poolHeatingVal, ['1', 'true', 'var', 'yes', 'evet', '0', 'false', 'yok', 'no', 'hayir'], true)
        );
        // Config homes_search_simple_order acik: eski ASP panel villaAra.asp siralamasi (bkz. simpleOrderClause);
        // musaitler once, kisi grubu ve "sadece bizde" boslugu kullanilmaz.
        $simpleOrder = !empty($this->app['homes_search_simple_order']);
        $orderPrefix = '';
        if ($mimicFrontend && $hasDate && !$simpleOrder) {
            $orderPrefix = 'is_available_flag DESC, ';
        }
        $sql .= "\nORDER BY " . ($simpleOrder
            ? $this->simpleOrderClause($orderBy)
            : $orderPrefix . $this->orderClause($orderBy, $orderByEk, $isFilterSelected));
        $sql .= "\nOFFSET {$offset} ROWS FETCH NEXT {$perPage} ROWS ONLY";

        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $total = $rows ? (int) $rows[0]['totalCount'] : 0;
        $siteDomain = $this->siteDomain($pdo, $siteId);
        $cdnBase = $this->cdnBase($siteDomain);

        $allCatIds = [];
        $rowsCatIds = [];
        foreach ($rows as $idx => $row) {
            $catIds = [];
            if (!empty($row['emlak_tipi'])) {
                $catIds[] = (int) $row['emlak_tipi'];
            }
            if (!empty($row['kategori'])) {
                foreach (explode(',', (string) $row['kategori']) as $cid) {
                    $cid = trim($cid);
                    if (is_numeric($cid) && (int) $cid > 0) {
                        $catIds[] = (int) $cid;
                    }
                }
            }
            $catIds = array_values(array_unique($catIds));
            $rowsCatIds[$idx] = $catIds;
            foreach ($catIds as $cid) {
                $allCatIds[$cid] = $cid;
            }
        }

        $tipTitles = $this->fetchTipTitles($pdo, array_values($allCatIds), $dbt);

        foreach ($rows as $idx => &$row) {
            unset($row['totalCount']);

            $row['evkodu'] = trim((string) ($row['evkodu'] ?? ''));
            $row['siralama'] = (int) ($row['siralama'] ?? 0);

            $isAvailable = true;
            if ($mimicFrontend) {
                if (isset($row['is_available_flag'])) {
                    $isAvailable = ((int) $row['is_available_flag'] === 1);
                }
                if (isset($row['gecemax']) && (int) $row['gecemax'] === 1) {
                    $isAvailable = false;
                }
            }
            unset($row['is_available_flag']);

            $hasPoolHeating = (isset($row['havuzisitma']) && ($row['havuzisitma'] === 'var' || $row['havuzisitma'] === true || $row['havuzisitma'] === 1 || $row['havuzisitma'] === '1'));
            $row['poolHeating'] = $hasPoolHeating;
            $row['hasPoolHeating'] = $hasPoolHeating;

            if ($mimicFrontend) {
                $row['isAvailable'] = $isAvailable;
            }

            if (isset($row['fiyat'])) {
                $row['fiyat'] = (int) round((float) $row['fiyat']);
            }
            $row['hasar_depozitosu'] = (int) ($row['hasar_depozitosu'] ?? 0);
            if (isset($row['girisbosluk']) && (int) $row['girisbosluk'] === 999) {
                $row['girisbosluk'] = null;
            }
            if (isset($row['cikisbosluk']) && (int) $row['cikisbosluk'] === 999) {
                $row['cikisbosluk'] = null;
            }

            if (isset($row['url'])) {
                $row['url'] = $this->fullHomeUrl((string) $row['url'], $siteDomain);
            }

            $resimStr = isset($row['resim']) ? (string) $row['resim'] : '';
            if ($resimStr !== '') {
                $liste = array_values(array_filter(array_map('trim', explode(',', $resimStr))));
                // Villa fotograflari yeni CDN yapisinda (/property/small/{villaId}/)
                $homeBase = Uploads::homeImageBase($cdnBase, (int) ($row['id'] ?? 0), $this->app);
                $row['resim_liste'] = array_map(function ($r) use ($homeBase) {
                    return $homeBase . $r;
                }, $liste);
                $row['kapak_resmi'] = $row['resim_liste'] ? $row['resim_liste'][0] : null;
            } else {
                $row['resim_liste'] = [];
                $row['kapak_resmi'] = null;
            }
            unset($row['resim']);

            $itemCategories = [];
            foreach ($rowsCatIds[$idx] ?? [] as $cid) {
                $itemCategories[] = [
                    'id'    => $cid,
                    'title' => $tipTitles[$cid] ?? '',
                ];
            }
            $row['categories'] = $itemCategories;
            unset($row['emlak_tipi'], $row['kategori']);
        }
        unset($row);

        if ($discountOnly && $rows) {
            $discounts = $this->matchingDiscounts($pdo, array_map('intval', array_column($rows, 'id')), $discountWhere, $discountParams);
            foreach ($rows as &$row) {
                if (isset($row['isAvailable']) && $row['isAvailable'] === false) {
                    continue;
                }
                $row['indirim'] = $discounts[(int) $row['id']] ?? null;
            }
            unset($row);
        }

        // kiralama_takvimi: villa Kiralama Takvimi'ne bagli mi (KiralamaTakvimi.CalendarHomes); Teklif Olustur'da logo gosterilir.
        if ($rows) {
            $calendarHomes = $this->calendarHomeIds($pdo, array_map('intval', array_column($rows, 'id')));
            foreach ($rows as &$row) {
                if (isset($row['isAvailable']) && $row['isAvailable'] === false) {
                    continue;
                }
                $row['kiralama_takvimi'] = isset($calendarHomes[(int) $row['id']]);
            }
            unset($row);
        }

        if ($mimicFrontend) {
            foreach ($rows as &$row) {
                if (isset($row['isAvailable']) && $row['isAvailable'] === false) {
                    $villaBaslik = !empty($row['baslik']) ? (string) $row['baslik'] : (!empty($row['title']) ? (string) $row['title'] : '');
                    $row = [
                        'id'          => (int) $row['id'],
                        'baslik'      => $villaBaslik,
                        'isAvailable' => false,
                        'siralama'    => (int) ($row['siralama'] ?? 0),
                    ];
                }
            }
            unset($row);
        }

        $this->response->success([
            'items' => $rows,
            'meta' => [
                'total'       => $total,
                'page'        => $page,
                'per_page'    => $perPage,
                'total_pages' => (int) ceil($total / $perPage),
                'date_from'   => $tarih1 ? $this->dISO($tarih1) : null,
                'date_to'     => $tarih2 ? $this->dISO($tarih2) : null,
                'total_days'  => $gun,
                'count'       => count($rows),
            ],
        ]);
    }

    /**
     * @param array<string,mixed> $c
     */
    private function buildSql(array $c): string
    {
        $homeRate = "TRY_CONVERT(decimal(18, 6), NULLIF(CONVERT(varchar(64), h.kur), ''))";
        $currencyRate = 'rate_num.rate';
        // Panel aramasi: villa agacin ilk iki seviyesindeki bir bolgeye bagliysa ust bolgesi eksik diye elenmez.
        // mimicFrontend: siteyle ayni sonuc icin eski (uc seviye zorunlu) kural korunur.
        $parentJoin = !empty($c['mimicFrontend']) ? 'INNER JOIN' : 'LEFT JOIN';
        $price = '(fiyatlar_num.sqfiyat + ISNULL(cleaning_fee.val, 0))';
        $hasarExpr = $c['hasarExpr'] ?? null;
        if ($hasarExpr !== null) {
            // Hasar depozitosu ekstra_doviz'de girilir; once villanin dovizine cevrilir (extra_conv asagida).
            $hasarExpr = "({$hasarExpr} * extra_conv.factor)";
        }

        $finRateId = (int) ($c['finRateId'] ?? 0);
        $finCurrencyId = (int) ($c['finCurrencyId'] ?? 0);
        $finRateApply = $finRateId > 0 && $finCurrencyId > 0 ? "
OUTER APPLY (
    SELECT TOP 1 TRY_CONVERT(decimal(18, 6), NULLIF(CONVERT(varchar(64), RD.Buy), '')) AS Buy
    FROM Finance.Currency FromC
    INNER JOIN Finance.RateDetail RD ON RD.FromCurrencyId = FromC.CurrencyId
        AND RD.ToCurrencyId = {$finCurrencyId}
        AND RD.RateId = {$finRateId}
    WHERE FromC.CurrencyName = h.doviz
) AS fin_rate" : "
CROSS APPLY (
    SELECT CAST(NULL AS decimal(18, 6)) AS Buy
) AS fin_rate";

        $hasDate = !empty($c['hasDate']);
        $kisasureli = !empty($c['kisasureli']);
        $gun = (int) ($c['gun'] ?? 0);
        $t1 = (string) ($c['t1'] ?? '');
        $t2 = (string) ($c['t2'] ?? '');

        $startDateSql = $hasDate
            ? ($kisasureli ? 'CONVERT(date, kisasureli.tarih)' : "CONVERT(date, '{$t1}', 104)")
            : 'CONVERT(date, GETDATE())';
        $endDateSql = $hasDate
            ? ($kisasureli ? 'CONVERT(date, kisasureli.tarih2)' : "CONVERT(date, '{$t2}', 104)")
            : 'CONVERT(date, GETDATE())';

        $nightSql = $hasDate
            ? ($kisasureli ? 'DATEDIFF(day, kisasureli.tarih, kisasureli.tarih2)' : (string) $gun)
            : '0';

        // Temizlik / hasar ucretinin dovizinden (ekstra_doviz) villanin dovizine carpan. Fiyat formulu villanin
        // dovizinde calistigi icin ucret once villanin dovizine cevrilir: ayni doviz 1, TL ucret 1 / villa kuru,
        // baska doviz (Finance son kur -> eski rate tablosu) / villa kuru. Kur bulunamazsa 1 (eski davranis).
        $extraCurrencySql = $c['extraCurrencySql'] ?? null;
        if ($extraCurrencySql === null) {
            $extraConvSql = "
CROSS APPLY (
    SELECT CAST(1 AS decimal(18, 6)) AS factor
) AS extra_conv";
        } else {
            $finExtraSql = $finRateId > 0 && $finCurrencyId > 0 ? "(
            SELECT TOP 1 NULLIF(TRY_CONVERT(decimal(18, 6), NULLIF(CONVERT(varchar(64), RDx.Buy), '')), 0)
            FROM Finance.Currency FromCx
            INNER JOIN Finance.RateDetail RDx ON RDx.FromCurrencyId = FromCx.CurrencyId
                AND RDx.ToCurrencyId = {$finCurrencyId}
                AND RDx.RateId = {$finRateId}
            WHERE FromCx.CurrencyName = extra_cur.cur
        )" : 'CAST(NULL AS decimal(18, 6))';
            $extraConvSql = "
CROSS APPLY (
    SELECT {$extraCurrencySql} AS cur
) AS extra_cur
CROSS APPLY (
    SELECT CAST(ISNULL(CASE
        WHEN extra_cur.cur = h.doviz THEN 1
        WHEN extra_cur.cur = 'tl' THEN 1 / NULLIF(rate_num.rate, 0)
        ELSE COALESCE(
            {$finExtraSql},
            (SELECT TOP 1 NULLIF(TRY_CONVERT(decimal(18, 6), NULLIF(CONVERT(varchar(64), rx.rate), '')), 0)
             FROM rate rx WHERE rx.CurrencyName = extra_cur.cur)
        ) / NULLIF(rate_num.rate, 0)
    END, 1) AS decimal(18, 10)) AS factor
) AS extra_conv";
        }

        $cleaningCross = $hasDate ? "
OUTER APPLY (
    SELECT TOP 1
        ISNULL(TRY_CONVERT(int, NULLIF(CONVERT(varchar(64), sz_cl.gece), '')), 0) AS gece,
        ISNULL(TRY_CONVERT(int, NULLIF(CONVERT(varchar(64), sz_cl.temizlikgece), '')), 0) AS temizlikgece,
        ISNULL(TRY_CONVERT(decimal(18, 6), NULLIF(CONVERT(varchar(64), sz_cl.temizlikFiyat), '')), 0) AS temizlikFiyat
    FROM sezonlar sz_cl
    WHERE sz_cl.site = 1
      AND sz_cl.islem = 'emlak'
      AND sz_cl.islem_id = h.id
      AND (
          ({$startDateSql} >= " . \App\Support\SqlDate::any('sz_cl.tarih1') . " AND {$startDateSql} <= " . \App\Support\SqlDate::any('sz_cl.tarih2') . ")
          OR
          ({$endDateSql} >= " . \App\Support\SqlDate::any('sz_cl.tarih1') . " AND {$endDateSql} <= " . \App\Support\SqlDate::any('sz_cl.tarih2') . ")
      )
    ORDER BY (CASE WHEN {$startDateSql} >= " . \App\Support\SqlDate::any('sz_cl.tarih1') . " AND {$startDateSql} <= " . \App\Support\SqlDate::any('sz_cl.tarih2') . " THEN 1 ELSE 0 END) DESC, sz_cl.id DESC
) AS cleaning
CROSS APPLY (
    SELECT CASE
        WHEN cleaning.temizlikgece > 0
             AND ({$nightSql} < cleaning.temizlikgece)
             AND cleaning.temizlikFiyat > 0
        THEN cleaning.temizlikFiyat * extra_conv.factor
        ELSE 0
    END AS val
) AS cleaning_fee" : "
CROSS APPLY (
    SELECT 0 AS gece, 0 AS temizlikgece, CAST(0 AS decimal(18, 6)) AS temizlikFiyat
) AS cleaning
CROSS APPLY (
    SELECT CAST(0 AS decimal(18, 6)) AS val
) AS cleaning_fee";

        return "
SELECT
    COUNT(*) OVER() AS totalCount,
    h.yatak_odasi, h.id, " . ($c['evkoduSelect'] ?? '') . "h.gavelBelgeNo,
    LTRIM(RTRIM(ISNULL(CONVERT(nvarchar(255), kanun.gavelBelgeNo), N''))) AS belge_no,
    ISNULL(kanun.gavel, 0) AS belge_pasif,
    " . $this->gavelDurationSelectSql('kanun') . " AS belge_sure_tipi,
    ISNULL(h.siralama, 0) AS siralama,
    h.url{$c['dbt']} AS url,
    h.title{$c['dbt']} AS title,
    h.kisa_icerik{$c['dbt']} AS kisa_icerik,
    CASE WHEN {$homeRate} > 0 THEN {$homeRate} ELSE 0 END AS kur,
    " . $this->homeTitleSql('h', "h.baslik{$c['dbt']}") . " AS baslik,
    " . $this->homeTitleSql('h', 'h.baslik') . " AS basliko,
    h.icerik{$c['dbt']},
    h.enlem, h.boylam, h.resim AS resim,
    h.ribbon{$c['dbt']} AS ribbon,
    h.ribbon2{$c['dbt']} AS ribbon2,
    h.yuzme_havuzu, h.kisi, h.oda_sayisi,
    CASE WHEN " . $this->poolHeatingExistsSql($this->db->pdo()) . " THEN 'var' ELSE 'yok' END AS havuzisitma,
    '{$c['doviz']}' AS doviz,
    d2.baslik{$c['dbt']} AS d2baslik,
    {$c['takvimSelect']}
    " . (!empty($c['availabilitySelect']) ? $c['availabilitySelect'] : '') . "
    CAST(ROUND( 
        (CASE
            WHEN h.doviz = '{$c['doviz']}' THEN {$price}
            WHEN h.doviz = 'tl' THEN ({$price} / NULLIF({$c['hedefKur']}, 0))
            WHEN '{$c['doviz']}' = 'tl' THEN ({$price} * {$currencyRate})
            ELSE ({$price} * {$currencyRate} / NULLIF({$c['hedefKur']}, 0))
        END), 0
    ) AS INT) AS fiyat,
    " . ($hasarExpr !== null ? "CAST(ROUND(
        (CASE
            WHEN h.doviz = '{$c['doviz']}' THEN {$hasarExpr}
            WHEN h.doviz = 'tl' THEN ({$hasarExpr} / NULLIF({$c['hedefKur']}, 0))
            WHEN '{$c['doviz']}' = 'tl' THEN ({$hasarExpr} * {$currencyRate})
            ELSE ({$hasarExpr} * {$currencyRate} / NULLIF({$c['hedefKur']}, 0))
        END), 0
    ) AS INT)" : '0') . " AS hasar_depozitosu,
    {$c['ksqlx']}
    h.banyo, 
    " . (empty($c['includeInactive']) ? '' : "h.aktif{$c['dbt']} AS aktif,") . "
    ISNULL(d1.baslik{$c['dbt']} + ' / ', '') + d2.baslik{$c['dbt']} AS bolgebaslik,
    mm.val AS mm,
    bosluklar.girisbosluk, bosluklar.cikisbosluk,
    h.emlak_tipi, h.kategori
FROM homes AS h
LEFT JOIN rate ON rate.CurrencyName = h.doviz
{$finRateApply}
CROSS APPLY (
    -- Villanin dovizinden TL'ye kur. Liste fiyati, fiyat filtresi ve fiyata gore siralama hep bu kuru kullanir.
    -- Hedef TL ise villanin sabit kuru (homes.kur > 0) once gelir; hedef baska dovizse sabit kur karismaz,
    -- guncel capraz kur kullanilir (fiyat hesaplama ile ayni kural). Sira: [sabit kur] -> Finance son kur -> sabit kur -> eski rate tablosu.
    SELECT COALESCE(
        " . ($c['doviz'] === 'tl' ? "CASE WHEN {$homeRate} > 0 THEN {$homeRate} END," : '') . "
        NULLIF(fin_rate.Buy, 0),
        CASE WHEN {$homeRate} > 0 THEN {$homeRate} END,
        TRY_CONVERT(decimal(18, 6), NULLIF(CONVERT(varchar(64), rate.rate), '')),
        CASE WHEN h.doviz = 'tl' THEN CAST(1 AS decimal(18, 6)) END
    ) AS rate
) AS rate_num
{$c['ksql']}
{$c['nettarihSql']}
{$c['takvimCross']}
CROSS APPLY (
    SELECT ISNULL(TRY_CONVERT(decimal(18, 6), NULLIF(CONVERT(varchar(64), (
        SELECT TOP 1 gece FROM sezonlar
        WHERE site = 1 AND islem = 'emlak' AND islem_id = h.id
          " . ($c['hasDate'] ? "AND LEN(CONVERT(date, '{$c['t1']}', 104)) >= 8 AND CONVERT(date, '{$c['t1']}', 104) BETWEEN " . \App\Support\SqlDate::any('tarih1') . ' AND ' . \App\Support\SqlDate::any('tarih2') : '') . "
    )), '')), 0) AS val
) AS mm
CROSS APPLY (
    SELECT
        ISNULL((SELECT TOP 1 DATEDIFF(day, CONVERT(date, od.tarih2, 103), " . ($c['hasDate'] ? "CONVERT(date, '{$c['t1']}', 103)" : 'GETDATE()') . ")
            FROM dolu od WHERE od.emlak = h.id AND od.Durum = 3
              " . ($c['hasDate'] ? "AND CONVERT(date, od.tarih2, 103) <= CONVERT(date, '{$c['t1']}', 104)" : '') . "
              AND CONVERT(date, od.tarih2, 103) >= CONVERT(date, GETDATE(), 103)
            ORDER BY od.tarih2 DESC), 999) AS girisbosluk,
        ISNULL((SELECT TOP 1 DATEDIFF(day, " . ($c['hasDate'] ? "CONVERT(date, '{$c['t2']}', 103)" : 'GETDATE()') . ", CONVERT(date, od.tarih, 103))
            FROM dolu od WHERE od.emlak = h.id AND od.Durum = 3
              " . ($c['hasDate'] ? "AND CONVERT(date, od.tarih, 103) >= CONVERT(date, '{$c['t2']}', 104)" : '') . "
            ORDER BY od.tarih ASC), 999) AS cikisbosluk
) AS bosluklar
CROSS APPLY ({$c['dsql2']}) AS fiyatlar
CROSS APPLY (
    SELECT TRY_CONVERT(decimal(18, 6), NULLIF(CONVERT(varchar(64), fiyatlar.sqfiyat), '')) AS sqfiyat
) AS fiyatlar_num
{$extraConvSql}
{$cleaningCross}
INNER JOIN tip t ON t.id = h.emlak_tipi
INNER JOIN destinations d2 ON d2.id = h.emlak_bolgesi
{$parentJoin} destinations d1 ON d1.id = d2.cat
{$parentJoin} destinations d0 ON d0.id = d1.cat
LEFT  JOIN destinations d ON d.id = d0.cat
LEFT  JOIN kanun7464 kanun ON kanun.homeId = h.id
WHERE " . (empty($c['includeInactive']) ? "h.aktif{$c['dbt']} = 1" : (empty($c['onlyInactive']) ? '1 = 1' : "ISNULL(h.aktif{$c['dbt']}, 0) <> 1")) . "
  AND d2.aktif = 1 AND (d1.id IS NULL OR d1.aktif = 1) AND t.aktif = 1
  AND fiyatlar_num.sqfiyat > 0
  AND rate_num.rate > 0
  AND " . $this->homesNotDeletedSql($this->db->pdo(), 'h') . "
  {$c['takvimWhere']}
";
    }

    /**
     * @return array{0:string,1:string,2:string}
     */
    private function takvimParts(
        bool $hasDate,
        string $takvimKuraliReq,
        int $gun,
        string $t1,
        string $t2,
        bool $mimicFrontend = false,
        bool $kisasureli = false
    ): array {
        $select = '0 AS gecemax, 0 AS sezongece,';
        $cross = '';
        $where = '';

        if (!$hasDate) {
            return [$select, $cross, $where];
        }

        if ($takvimKuraliReq === '1') {
            $select = '0 AS gecemax, sezon.gece AS sezongece,';
            $cross = "CROSS APPLY (
                SELECT TOP 1 ISNULL(TRY_CONVERT(decimal(18, 6), NULLIF(CONVERT(varchar(64), gece), '')), 0) AS gece,
                ISNULL((SELECT DATEDIFF(day, MAX(CONVERT(date, dd.tarih2, 104)), CONVERT(date, '{$t1}', 104)) FROM dolu dd WHERE dd.emlak = h.id AND dd.durum = 3 AND CONVERT(date, dd.tarih2, 104) <= CONVERT(date, '{$t1}', 104)), ISNULL(TRY_CONVERT(decimal(18, 6), NULLIF(CONVERT(varchar(64), gece), '')), 0)) AS girisara,
                ISNULL((SELECT DATEDIFF(day, CONVERT(date, '{$t2}', 104), MIN(CONVERT(date, dd.tarih, 104))) FROM dolu dd WHERE dd.emlak = h.id AND dd.durum = 3 AND CONVERT(date, dd.tarih, 104) >= CONVERT(date, '{$t2}', 104)), ISNULL(TRY_CONVERT(decimal(18, 6), NULLIF(CONVERT(varchar(64), gece), '')), 0)) AS cikisara
                FROM sezonlar
                WHERE site = 1 AND islem = 'emlak' AND islem_id = h.id AND LEN(tarih2) = 10
                  AND CONVERT(date, '{$t1}', 104) >= " . \App\Support\SqlDate::any('sezonlar.tarih1') . "
                  AND CONVERT(date, '{$t1}', 104) <= " . \App\Support\SqlDate::any('sezonlar.tarih2') . "
            ) AS sezon ";
            $where = " AND (sezon.girisara >= sezon.gece OR sezon.girisara = 0)
                       AND (sezon.cikisara >= sezon.gece OR sezon.cikisara = 0)
                       AND DATEDIFF(day, CONVERT(date, '{$t1}', 104), CONVERT(date, '{$t2}', 104)) >= sezon.gece ";
        } elseif ($gun !== 0) {
            $cross = "CROSS APPLY (
                SELECT TOP 1 ISNULL(TRY_CONVERT(decimal(18, 6), NULLIF(CONVERT(varchar(64), gece), '')), 0) AS gece
                FROM sezonlar
                WHERE site = 1 AND islem = 'emlak' AND islem_id = h.id AND LEN(tarih2) = 10
                  AND CONVERT(date, '{$t1}', 104) >= " . \App\Support\SqlDate::any('sezonlar.tarih1') . "
                  AND CONVERT(date, '{$t1}', 104) <= " . \App\Support\SqlDate::any('sezonlar.tarih2') . "
            ) AS sezon ";
            $select = " sezon.gece, (CASE WHEN DATEDIFF(day, CONVERT(date, '{$t1}', 104), CONVERT(date, '{$t2}', 104)) >= sezon.gece THEN 0 ELSE 1 END) AS gecemax, sezon.gece AS sezongece, ";
            if ($mimicFrontend && !$kisasureli) {
                $where = " AND DATEDIFF(day, CONVERT(date, '{$t1}', 104), CONVERT(date, '{$t2}', 104)) >= sezon.gece ";
            }
        }

        return [$select, $cross, $where];
    }

    private function fiyatParcasi(bool $hasDate, string $netTarih, bool $kisasureli, int $siteId, string $t1, string $t2, bool $sadeceFiyatli = false, bool $sadeceGuncelSezon = false): string
    {
        if (!$hasDate) {
            // Chatbot (mimicFrontend=1): tarih verilmediginde bitmis sezonlarin fiyati kullanilmaz; bugun devam eden
            // ve gelecekteki sezonlara bakilir. Diger ekranlarda kosul bostur, davranis degismez.
            $guncel = $sadeceGuncelSezon
                ? ' AND ' . \App\Support\SqlDate::any('sezonlar.tarih2') . ' >= CAST(GETDATE() AS date)'
                : '';
            // sadeceFiyatli (katalog): sezon fiyati olmayan villa 0 alir ve "sqfiyat > 0" ile elenir;
            // eski davranista fiyatsiz villa 1 fiyatla listelenir (diger ekranlar degismez).
            if ($sadeceFiyatli) {
                $num = "TRY_CONVERT(decimal(18, 6), NULLIF(CONVERT(varchar(64), fiyat), ''))";
                return "SELECT ISNULL((SELECT MIN({$num}) FROM sezonlar WHERE islem_id = h.id AND site = 1 AND islem = 'emlak' AND {$num} > 0{$guncel}), 0) AS sqfiyat";
            }
            return "SELECT ISNULL((SELECT TOP 1 fiyat FROM sezonlar WHERE islem_id = h.id AND site = 1{$guncel} ORDER BY fiyat ASC), 1) AS sqfiyat";
        }
        if ($netTarih === '0') {
            return 'SELECT nettarih.fiyat AS sqfiyat';
        }
        $args = $kisasureli
            ? "kisasureli.tarih, kisasureli.tarih2, h.id, {$siteId}"
            : "CONVERT(date, '{$t1}', 104), CONVERT(date, '{$t2}', 104), h.id, 1";

        // Config homes_search_include_zero_price: Fn_yenifiyathesapla 0 dondururse (orn. KayakoyVillas'ta satisa
        // kapali villa) eski panelin Fn_yenifiyathesapla2 fiyati kullanilir (villaAra.asp ile ayni sonuc ve fiyat).
        // Iki fonksiyonda da fiyati olmayan (sezon fiyati girilmemis) villa "sqfiyat > 0" ile yine elenir.
        if (!empty($this->app['homes_search_include_zero_price'])) {
            return "SELECT ISNULL(NULLIF(dbo.Fn_yenifiyathesapla({$args}), 0), dbo.Fn_yenifiyathesapla2({$args})) AS sqfiyat";
        }

        return "SELECT dbo.Fn_yenifiyathesapla({$args}) AS sqfiyat";
    }

    /**
     * @return array{0:string,1:string}
     */
    private function kisasureliParts(bool $hasDate, bool $kisasureli, string $geceSql): array
    {
        if (!($hasDate && $kisasureli)) {
            return ['', ''];
        }

        $ksqlx = 'CONVERT(varchar, kisasureli.tarih, 104) AS tarih1, CONVERT(varchar, kisasureli.tarih2, 104) AS tarih2,';
        $ksql = "CROSS APPLY (
            SELECT TOP 1
                tarih2 AS tarih,
                DATEADD(DAY, DATEDIFF(DAY, tarih2,
                    (SELECT MIN(d2.tarih) FROM dolu d2 WHERE d2.emlak = dolu.emlak AND d2.durum = 3 AND d2.tarih >= dolu.tarih2)
                ), tarih2) AS tarih2
            FROM dolu
            WHERE emlak = h.id AND durum = 3
              AND DATEDIFF(DAY, tarih2,
                    (SELECT MIN(d2.tarih) FROM dolu d2 WHERE d2.emlak = dolu.emlak AND d2.durum = 3 AND d2.tarih >= dolu.tarih2)
                  ) IN ({$geceSql})
              AND CONVERT(date, tarih, 103) >= CONVERT(date, GETDATE(), 103)
              AND CONVERT(date, tarih2, 103) >= CONVERT(date, GETDATE(), 103)
        ) AS kisasureli";

        return [$ksqlx, $ksql];
    }

    private function nettarihParcasi(bool $hasDate, string $netTarih, int $minTL, int $maxTL, int $season, int $currentYear, int $siteId): string
    {
        if (!($hasDate && $netTarih === '0')) {
            return '';
        }
        $maxForNet = $maxTL > 0 ? $maxTL : 99999999;

        return "CROSS APPLY (
            SELECT TOP 1 * FROM dbo.musaitlik({$season}, {$season}, {$currentYear}, h.id, {$siteId})
            WHERE TRY_CONVERT(decimal(18, 6), NULLIF(CONVERT(varchar(64), fiyat), '')) * rate_num.rate BETWEEN {$minTL} AND {$maxForNet}
              AND (SELECT TOP 1 COUNT(dolu.id) FROM dolu
                  WHERE dolu.emlak = h.id AND dolu.durum = 3
                    AND ((DATEADD(day, -1, tarih2) BETWEEN dolu.tarih AND dolu.tarih2)
                      OR (DATEADD(day, +1, tarih1) BETWEEN dolu.tarih AND dolu.tarih2)
                      OR (dolu.tarih BETWEEN DATEADD(day, 1, tarih1) AND DATEADD(day, -1, tarih2))
                      OR (dolu.tarih2 BETWEEN DATEADD(day, 1, tarih1) AND DATEADD(day, -1, tarih2)))
              ) = 0
        ) AS nettarih";
    }

    /**
     * Config homes_search_simple_order acikken siralama: eski ASP panel villaAra.asp ile ayni.
     * 0/7 (Gelismis Siralama): h.siralama, h.id; 1/2: id; 3/4: fiyatlar.sqfiyat * kur; 5/6: kisi.
     * Esitlerde sabit sira icin sona h.id ASC eklenir (ASP'de yoktu).
     */
    private function simpleOrderClause(int $orderBy): string
    {
        switch ($orderBy) {
            case 1:
                return 'h.id ASC';
            case 2:
                return 'h.id DESC';
            case 3:
                return '(fiyatlar_num.sqfiyat * rate_num.rate) ASC, h.id ASC';
            case 4:
                return '(fiyatlar_num.sqfiyat * rate_num.rate) DESC, h.id ASC';
            case 5:
                return 'h.kisi ASC, h.id ASC';
            case 6:
                return 'h.kisi DESC, h.id ASC';
            default:
                return 'h.siralama ASC, h.id ASC';
        }
    }

    private function orderClause(int $orderBy, string $orderByEk, bool $isFilterSelected): string
    {
        if ($isFilterSelected) {
            $gelismis = "(CASE WHEN (CASE WHEN LOWER(LTRIM(RTRIM(CONVERT(nvarchar(10), h.sadece_bizde)))) IN (N'1', N'true', N'evet') THEN 1 ELSE 0 END) = 1 AND bosluklar.girisbosluk = 0 AND bosluklar.cikisbosluk = 0 THEN 1 ELSE 0 END) DESC, "
                . "(CASE WHEN (CASE WHEN LOWER(LTRIM(RTRIM(CONVERT(nvarchar(10), h.sadece_bizde)))) IN (N'1', N'true', N'evet') THEN 1 ELSE 0 END) = 1 AND ((bosluklar.girisbosluk = 0 AND mm.val <= bosluklar.cikisbosluk) OR (bosluklar.cikisbosluk = 0 AND mm.val <= bosluklar.girisbosluk)) THEN 1 ELSE 0 END) DESC, ";
        } else {
            $gelismis = '';
        }

        switch ($orderBy) {
            case 1:
                $clause = $orderByEk . $gelismis . ' h.id ASC';
                break;
            case 2:
                $clause = $orderByEk . $gelismis . ' h.id DESC';
                break;
            // Fiyata gore siralama: kullanici fiyat sirasi istedi; once kisi (orderByEk) ya da "sadece bizde" boslugu
            // (gelismis) ile gruplamak fiyatlari karisik gosteriyordu. Listede gosterilen tutarin (konaklama + temizlik)
            // TL karsiligina gore siralanir; boylece farkli dovizdeki villalar da dogru sirada gelir.
            case 3:
                $clause = ' ' . self::PRICE_SORT_SQL . ' ASC';
                break;
            case 4:
                $clause = ' ' . self::PRICE_SORT_SQL . ' DESC';
                break;
            case 5:
                $clause = $gelismis . ' h.kisi ASC, h.siralama ASC';
                break;
            case 6:
                $clause = $gelismis . ' h.kisi DESC, h.siralama ASC';
                break;
            case 0:
            case 7:
            default:
                $clause = $orderByEk . $gelismis . ' h.siralama ASC, h.id ASC';
                break;
        }

        if (!preg_match('/h\.id (ASC|DESC)\s*$/i', $clause)) {
            $clause .= ', h.id ASC';
        }

        return $clause;
    }

    // ── İstek yardımcıları ───────────────────────────────────────────────────────

    private function p(string $key, string $default = ''): string
    {
        $val = $_GET[$key] ?? ($_POST[$key] ?? $default);

        return trim((string) $val);
    }

    private function pInt(string $key, int $default = 0): int
    {
        $v = $this->p($key);

        return is_numeric($v) ? (int) $v : $default;
    }

    private function siteId(): int
    {
        foreach (['site', 'site_id', 'siteId', 'currentSite', 'currentSiteId'] as $key) {
            $value = $this->p($key);
            if (is_numeric($value) && (int) $value > 0) {
                return (int) $value;
            }
        }

        return defined('PRICE_SITE') ? max(1, (int) constant('PRICE_SITE')) : 1;
    }

    private function siteSuffix(int $siteId): string
    {
        if ($siteId <= 1) {
            return '';
        }

        $suffixes = $this->app['site_column_suffixes'] ?? [];
        if (is_array($suffixes)) {
            $suffix = $suffixes[$siteId] ?? ($suffixes[(string) $siteId] ?? null);
            if ($suffix !== null) {
                return $this->safeSuffix((string) $suffix);
            }
        }

        return '_s' . $siteId;
    }

    /**
     * tip=7&tip=12 gibi tekrarlı parametreleri virgülle birleştirir.
     */
    private function multiQuery(string $key): string
    {
        $values = [];
        $raw = $_SERVER['QUERY_STRING'] ?? '';
        if ($raw !== '') {
            foreach (explode('&', $raw) as $pair) {
                $kv = explode('=', $pair);
                if (count($kv) >= 2 && urldecode($kv[0]) === $key) {
                    $val = trim(urldecode($kv[1]));
                    if ($val !== '') {
                        $values[] = $val;
                    }
                }
            }
        }

        return $values ? implode(',', $values) : '';
    }

    /**
     * @return DateTime|null
     */
    private function parseDate(string $s)
    {
        if ($s === '') {
            return null;
        }
        foreach (['Y-m-d', 'd.m.Y', 'm/d/Y'] as $fmt) {
            $d = DateTime::createFromFormat($fmt, $s);
            if ($d !== false) {
                $d->setTime(0, 0, 0);

                return $d;
            }
        }

        return null;
    }

    private function d104(?DateTime $d): string
    {
        return $d ? $d->format('d.m.Y') : '';
    }

    /**
     * Kiralama Takvimi'ne bagli villalar (id => true). Tablo olmayan kurulumda bos.
     *
     * @param array<int,int> $homeIds
     * @return array<int,bool>
     */
    private function calendarHomeIds(PDO $pdo, array $homeIds): array
    {
        if ($homeIds === [] || $pdo->query("SELECT OBJECT_ID('KiralamaTakvimi.CalendarHomes', 'U')")->fetchColumn() === null) {
            return [];
        }
        $idList = implode(',', array_map('intval', $homeIds));
        $ids = $pdo->query('SELECT DISTINCT homesId FROM KiralamaTakvimi.CalendarHomes WHERE homesId IN (' . $idList . ')')->fetchAll(PDO::FETCH_COLUMN);

        return array_fill_keys(array_map('intval', $ids), true);
    }

    /**
     * Villa basina eslesen en yuksek oranli indirim: { oran, tarih1, tarih2 } (tarihler Y-m-d).
     *
     * @param array<int,int> $homeIds
     * @param array<string,mixed> $params
     * @return array<int,array{oran:float,tarih1:string,tarih2:string}>
     */
    private function matchingDiscounts(PDO $pdo, array $homeIds, string $where, array $params): array
    {
        $idList = implode(',', array_map('intval', $homeIds));
        $stmt = $pdo->prepare('SELECT emlak, oran, CONVERT(varchar(10), tarih1, 23) AS tarih1, CONVERT(varchar(10), tarih2, 23) AS tarih2
            FROM (
                SELECT ind.emlak, ind.oran, ind.tarih1, ind.tarih2,
                       ROW_NUMBER() OVER (PARTITION BY ind.emlak ORDER BY ind.oran DESC, ind.tarih1) AS rn
                FROM indirimler ind
                WHERE ind.emlak IN (' . $idList . ') AND ' . $where . '
            ) x
            WHERE rn = 1');
        $stmt->execute($params);

        $result = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $result[(int) $row['emlak']] = [
                'oran' => (float) $row['oran'],
                'tarih1' => (string) $row['tarih1'],
                'tarih2' => (string) $row['tarih2'],
            ];
        }

        return $result;
    }

    private function dISO(?DateTime $d): string
    {
        return $d ? $d->format('Y-m-d') : '';
    }

    private function safeIntList(string $s): string
    {
        $parts = array_map('intval', explode(',', $s));
        $valid = array_filter($parts, function ($v) {
            return $v > 0;
        });

        return $valid ? implode(',', $valid) : '';
    }

    private function fullHomeUrl(string $url, string $domain = ''): string
    {
        $url = trim($url);
        if ($url === '' || preg_match('#^https?://#i', $url) === 1) {
            return $url;
        }

        $domain = $domain !== '' ? $domain : (defined('Domain') ? (string) constant('Domain') : '');
        $domain = $this->normalizeDomain($domain);

        return $domain !== '' ? $domain . '/' . ltrim($url, '/') : $url;
    }

    private function cdnBase(string $siteDomain): string
    {
        $domain = defined('Cdn') ? (string) constant('Cdn') : '';
        if (trim($domain) === '') {
            $domain = defined('Domain') ? (string) constant('Domain') : $siteDomain;
        }
        $domain = $this->normalizeDomain($domain);

        return $domain !== '' ? $domain . '/uploads/small/' : '/uploads/small/';
    }

    private function siteDomain(PDO $pdo, int $siteId): string
    {
        if ($siteId <= 1) {
            return defined('Domain') ? $this->normalizeDomain((string) constant('Domain')) : '';
        }

        $queries = $this->app['homes_site_domain_queries'] ?? [];
        $query = is_array($queries)
            ? (string) ($queries[$siteId] ?? ($queries[(string) $siteId] ?? ''))
            : '';
        if (trim($query) === '') {
            return defined('Domain') ? $this->normalizeDomain((string) constant('Domain')) : '';
        }

        try {
            $row = $pdo->query($query)->fetch(PDO::FETCH_ASSOC);
        } catch (\PDOException $e) {
            return defined('Domain') ? $this->normalizeDomain((string) constant('Domain')) : '';
        }

        if (!is_array($row)) {
            return defined('Domain') ? $this->normalizeDomain((string) constant('Domain')) : '';
        }

        $domain = trim((string) ($row['domain'] ?? reset($row)));

        return $domain !== ''
            ? $this->normalizeDomain($domain)
            : (defined('Domain') ? $this->normalizeDomain((string) constant('Domain')) : '');
    }

    private function normalizeDomain(string $domain): string
    {
        $domain = rtrim(trim($domain), '/');
        if ($domain !== '' && preg_match('#^https?://#i', $domain) !== 1) {
            $domain = 'https://' . $domain;
        }

        return $domain;
    }

    /**
     * genel{dbt} ya da genel tablosundaki site ayarları (küçük harfe çevrilmiş).
     *
     * @return array<string,mixed>
     */
    private function genelSettings(PDO $pdo, int $siteId, string $dbt): array
    {
        $table = 'genel' . $dbt;
        try {
            $row = $pdo->query("SELECT TOP 1 * FROM {$table}")->fetch(PDO::FETCH_ASSOC);
        } catch (\PDOException $e) {
            $row = false;
        }

        if (!is_array($row) && $dbt !== '') {
            try {
                $row = $pdo->query('SELECT TOP 1 * FROM genel')->fetch(PDO::FETCH_ASSOC);
            } catch (\PDOException $e) {
                $row = false;
            }
        }

        if (!is_array($row)) {
            return [];
        }

        return array_change_key_case($row, CASE_LOWER);
    }

    private function safeSuffix(string $suffix): string
    {
        return $suffix === '' || preg_match('/^_[A-Za-z0-9]+$/', $suffix) === 1 ? $suffix : '';
    }

    /**
     * Verilen tablodaki (destinations / tip) alt kimlikleri (cat kolonundan) özyinelemeli çözer.
     *
     * @param PDO $pdo
     * @param string $table
     * @param int[] $parentIds
     * @return int[]
     */
    private function resolveDescendantIds(PDO $pdo, string $table, array $parentIds): array
    {
        if ($parentIds === []) {
            return [];
        }

        $allIds = array_combine($parentIds, $parentIds);

        try {
            $stmt = $pdo->query("SELECT id, cat FROM {$table}");
            $rows = $stmt ? $stmt->fetchAll(PDO::FETCH_ASSOC) : [];

            $childrenByParent = [];
            foreach ($rows as $row) {
                $id = (int) ($row['id'] ?? 0);
                $cat = (int) ($row['cat'] ?? 0);
                if ($id > 0 && $cat > 0) {
                    $childrenByParent[$cat][] = $id;
                }
            }

            $queue = $parentIds;
            while ($queue !== []) {
                $current = array_pop($queue);
                if (isset($childrenByParent[$current])) {
                    foreach ($childrenByParent[$current] as $childId) {
                        if (!isset($allIds[$childId])) {
                            $allIds[$childId] = $childId;
                            $queue[] = $childId;
                        }
                    }
                }
            }
        } catch (\Throwable $e) {
            // Hata durumunda parent kimlikler korunur
        }

        return array_values($allIds);
    }

    /** @var string|null */
    private $poolHeatingExistsSqlCache = null;

    /**
     * Villanin havuz isitmasi olup olmadigini kontrol eden SQL EXISTS ifadesi.
     * Once ekstra servisleri (HomesExtraPaymentPrices / HomesExtraPayments) kontrol eder;
     * ekstra serviste havuz isitma tanimi yoksa sezonlar.isitmaFiyat'a duser.
     */
    private function poolHeatingExistsSql(PDO $pdo): string
    {
        if ($this->poolHeatingExistsSqlCache !== null) {
            return $this->poolHeatingExistsSqlCache;
        }

        $extraDefinedParts = [];
        $extraActiveParts = [];

        if ($this->tableExists($pdo, 'dbo.HomesExtraPaymentPrices')
            && $this->tableExists($pdo, 'dbo.HomesExtraPaymentTypes')
        ) {
            $newMatch = '('
                . $this->heatingTextMatchSql('ept.Code')
                . ' OR ' . $this->heatingTextMatchSql('ept.Name')
                . ' OR ' . $this->heatingTextMatchSql('ept.HomeColumnBase')
                . ' OR ' . $this->heatingTextMatchSql('ep.Description')
                . ')';
            $newBase = "SELECT 1
                FROM dbo.HomesExtraPaymentPrices ep
                INNER JOIN dbo.HomesExtraPaymentTypes ept ON ept.ExtraPaymentTypeId = ep.ExtraPaymentTypeId
                WHERE ep.HomesId = h.id
                  AND ISNULL(ep.IsDeleted, 0) = 0
                  AND ISNULL(ept.IsDeleted, 0) = 0
                  AND TRY_CONVERT(date, ep.EndDate) >= CAST(GETDATE() AS date)
                  AND {$newMatch}";
            $extraDefinedParts[] = "EXISTS ({$newBase})";
            $extraActiveParts[] = "EXISTS ({$newBase} AND ISNULL(ep.Value, 0) > 0)";
        }

        if ($this->tableExists($pdo, 'dbo.HomesExtraPayments')) {
            $legacyMatch = $this->heatingTextMatchSql('lep.title');
            $legacyBase = "SELECT 1
                FROM dbo.HomesExtraPayments lep
                WHERE lep.homesId = h.id
                  AND TRY_CONVERT(date, lep.end_date) >= CAST(GETDATE() AS date)
                  AND {$legacyMatch}";
            $extraDefinedParts[] = "EXISTS ({$legacyBase})";
            $extraActiveParts[] = "EXISTS ({$legacyBase} AND ISNULL(lep.amount, 0) > 0)";
        }

        $seasonFallback = '';
        if ($this->tableHasColumn($pdo, 'dbo.sezonlar', 'isitmaFiyat')) {
            $seasonFallback = "EXISTS (
                SELECT 1
                FROM sezonlar sz_isitma
                WHERE sz_isitma.islem_id = h.id
                  AND sz_isitma.islem = 'emlak'
                  AND " . \App\Support\SqlDate::any('sz_isitma.tarih1') . " > CONVERT(date, GETDATE(), 104)
                  AND ISNULL(sz_isitma.isitmaFiyat, 0) > 0
            )";
        }

        if ($extraActiveParts === []) {
            return $this->poolHeatingExistsSqlCache = ($seasonFallback !== '' ? $seasonFallback : '1 = 0');
        }

        $extraActive = '(' . implode(' OR ', $extraActiveParts) . ')';
        $extraDefined = '(' . implode(' OR ', $extraDefinedParts) . ')';
        if ($seasonFallback === '') {
            return $this->poolHeatingExistsSqlCache = $extraActive;
        }

        return $this->poolHeatingExistsSqlCache = "({$extraActive} OR (NOT {$extraDefined} AND {$seasonFallback}))";
    }

    private function heatingTextMatchSql(string $expr): string
    {
        $norm = "LOWER(ISNULL(CONVERT(nvarchar(511), {$expr}), N''))";

        return "({$norm} LIKE N'%ısıtma%' OR {$norm} LIKE N'%isitma%' OR {$norm} LIKE N'%pool%heat%' OR {$norm} LIKE N'%heat%pool%')";
    }

    /**
     * Verilen tip kimlikleri icin [id => title] haritasi doner.
     *
     * @param array<int> $ids
     * @return array<int,string>
     */
    private function fetchTipTitles(PDO $pdo, array $ids, string $dbt): array
    {
        if ($ids === []) {
            return [];
        }

        $titleCol = 'baslik';
        if ($dbt !== '') {
            try {
                $colCheck = strtolower('baslik' . $dbt);
                $stmtCol = $pdo->prepare("SELECT 1 FROM INFORMATION_SCHEMA.COLUMNS WHERE LOWER(TABLE_NAME) = 'tip' AND LOWER(COLUMN_NAME) = :col");
                $stmtCol->execute([':col' => $colCheck]);
                if ($stmtCol->fetchColumn() !== false) {
                    $titleCol = "COALESCE(NULLIF(baslik{$dbt}, ''), baslik, '')";
                }
            } catch (\Throwable $e) {
                $titleCol = 'baslik';
            }
        }

        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $sql = "SELECT id, {$titleCol} AS title FROM dbo.tip WHERE id IN ({$placeholders})";

        $stmt = $pdo->prepare($sql);
        $stmt->execute(array_values($ids));

        $map = [];
        while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
            $map[(int) $row['id']] = trim((string) ($row['title'] ?? ''));
        }

        return $map;
    }

    /** @var array<string,bool> */
    private $schemaCache = [];

    /**
     * homes tablosunda ilgili kolonun var olup olmadığını kontrol eder.
     */
    private function homesHasColumn(PDO $pdo, string $column): bool
    {
        return $this->tableHasColumn($pdo, 'dbo.homes', $column);
    }

    private function tableHasColumn(PDO $pdo, string $table, string $column): bool
    {
        $cacheKey = 'col:' . $table . '.' . $column;
        if (array_key_exists($cacheKey, $this->schemaCache)) {
            return $this->schemaCache[$cacheKey];
        }
        try {
            $stmt = $pdo->prepare('SELECT CASE WHEN COL_LENGTH(:tbl, :col) IS NULL THEN 0 ELSE 1 END');
            $stmt->execute([':tbl' => $table, ':col' => $column]);
            $exists = (int) $stmt->fetchColumn() === 1;
        } catch (\Throwable $e) {
            $exists = false;
        }

        return $this->schemaCache[$cacheKey] = $exists;
    }

    private function tableExists(PDO $pdo, string $table): bool
    {
        $cacheKey = 'tbl:' . $table;
        if (array_key_exists($cacheKey, $this->schemaCache)) {
            return $this->schemaCache[$cacheKey];
        }
        try {
            $stmt = $pdo->prepare("SELECT CASE WHEN OBJECT_ID(:tbl, 'U') IS NULL THEN 0 ELSE 1 END");
            $stmt->execute([':tbl' => $table]);
            $exists = (int) $stmt->fetchColumn() === 1;
        } catch (\Throwable $e) {
            $exists = false;
        }

        return $this->schemaCache[$cacheKey] = $exists;
    }

    /**
     * Fiyat hesaplama (CalculateController) ile ayni kur kaynagi: son Finance.Rate ve varsayilan para birimi.
     * Finance tablolari yoksa [0, 0] doner; o zaman eski `rate` tablosu kullanilir.
     *
     * @return array{0:int,1:int} [RateId, ToCurrencyId]
     */
    private function financeRate(PDO $pdo): array
    {
        if (!$this->tableExists($pdo, 'Finance.Rate') || !$this->tableExists($pdo, 'Finance.RateDetail')
            || !$this->tableExists($pdo, 'Finance.Currency')) {
            return [0, 0];
        }
        $currencyId = defined('DEFAULT_CURRENCY_ID') ? (int) constant('DEFAULT_CURRENCY_ID') : 1;
        if (defined('RATE_ID')) {
            return [(int) constant('RATE_ID'), $currencyId];
        }
        try {
            $rateId = (int) $pdo->query('SELECT TOP 1 RateId FROM Finance.Rate ORDER BY RateId DESC')->fetchColumn();
        } catch (\Throwable $e) {
            $rateId = 0;
        }

        return [$rateId, $rateId > 0 ? $currencyId : 0];
    }

    /** Finance'taki son kurla 1 birim $currencyName'in varsayilan para birimi (TL) karsiligi; yoksa 0. */
    private function financeBuy(PDO $pdo, int $rateId, int $toCurrencyId, string $currencyName): float
    {
        if ($rateId <= 0 || $toCurrencyId <= 0) {
            return 0.0;
        }
        try {
            $stmt = $pdo->prepare(
                'SELECT TOP 1 RD.Buy FROM Finance.Currency FromC
                 INNER JOIN Finance.RateDetail RD ON RD.FromCurrencyId = FromC.CurrencyId
                    AND RD.ToCurrencyId = :to AND RD.RateId = :rid
                 WHERE FromC.CurrencyName = :name'
            );
            $stmt->execute([':to' => $toCurrencyId, ':rid' => $rateId, ':name' => $currencyName]);
            $buy = $stmt->fetchColumn();

            return $buy !== false ? (float) $buy : 0.0;
        } catch (\Throwable $e) {
            return 0.0;
        }
    }
}
