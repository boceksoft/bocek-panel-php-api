<?php

declare(strict_types=1);

namespace App\Support;

/*
 * Rezervasyonun isitmali havuz kolonlari (config 'reservation_extras.pool').
 *
 * Varsayilan villavillam / ovillam paneli: kayitlar.isitmaliHavuzBool (secim) + kayitlar.isitmaliHavuz (tutar).
 * garantivillam ve kiralikvillakalkanda panellerinde bu kolonlar yok, sadece kayitlar.isitma (tutar) var: site
 * SendReservation misafir isitmayi secerse tutari, secmezse 0 yazar. Bu sitelerde app.local.php'de pool ayari
 * yazilmamissa varsayilan kolonlar bulunamaz ve isitma Natsisa'da hic gorunmez. Bu yuzden pool icin yerel ayar
 * verilmemisse ve varsayilan tutar kolonu yoksa ama kayitlar.isitma varsa, garantivillam ayarina dusulur:
 *   ['flag_column' => '', 'amount_column' => 'isitma', 'amount_format' => 'number']
 */
final class ReservationPoolColumns
{
    public const LEGACY_POOL = ['flag_column' => '', 'amount_column' => 'isitma', 'amount_format' => 'number'];

    /**
     * @param array<string,mixed> $extras birlesmis reservation_extras (varsayilan + yerel)
     * @param array<string,mixed> $local  yerel reservation_extras (app.local.php)
     * @param callable(string):bool $has  kayitlar'da kolon var mi (buyuk/kucuk harf duyarsiz)
     * @return array<string,mixed> pool ayari uygulanmis $extras
     */
    public static function resolve(array $extras, array $local, callable $has): array
    {
        if (isset($local['pool'])) {
            return $extras;
        }
        $pool = is_array($extras['pool'] ?? null) ? $extras['pool'] : [];
        $amount = (string) ($pool['amount_column'] ?? '');
        if (($amount === '' || !$has($amount)) && $has((string) self::LEGACY_POOL['amount_column'])) {
            $extras['pool'] = array_replace($pool, self::LEGACY_POOL);
        }

        return $extras;
    }
}
