<?php

declare(strict_types=1);

namespace App\Support;

/**
 * Havuz isitmasi sezonlar.isitmaFiyat yerine ekstra ucretlerde (dbo.HomesExtraPayments) tutulan siteler.
 *
 * Ayri Natsisa ayari yoktur: Kiralama Takvimi aktarimiyla (api/app/classes/IsitmaEkstra.php) ayni sabit okunur,
 * sitenin api/config.php dosyasindaki "const IsitmaEkstraUcret = true;". Sabit yoksa / false ise eski davranis surer
 * (isitma sezona yazilir; orn. villavillam, kiralikvillakalkanda, ASP siteler).
 */
final class HeatingExtra
{
    public static function enabled(): bool
    {
        return defined('IsitmaEkstraUcret') && constant('IsitmaEkstraUcret') === true;
    }

    /** Ek ucret tipi setup'in havuz isitma tipi mi (Code ya da HomeColumnBase "isitma")? */
    public static function isType(string $code, string $homeColumnBase): bool
    {
        return strtolower(trim($code)) === 'isitma' || strtolower(trim($homeColumnBase)) === 'isitma';
    }

    /**
     * Ek ucretin adi havuz isitma mi? api/app/classes/IsitmaEkstra.php isitmaMi ile ayni kural:
     * havuz gecmiyorsa sadece yalin "isitma" sayilir (jakuzi / yerden isitma ayri hizmettir).
     */
    public static function isTitle(string $title): bool
    {
        $title = str_replace(['İ', 'I', 'ı', 'Ü', 'ü', 'i̇'], ['i', 'i', 'i', 'u', 'u', 'i'], $title);
        $title = trim((string) preg_replace('/\s+/u', ' ', mb_strtolower($title, 'UTF-8')));
        if (strpos($title, 'pool') !== false && strpos($title, 'heat') !== false) {
            return true;
        }
        if (strpos($title, 'isit') === false) {
            return false;
        }

        return strpos($title, 'havuz') !== false
            || preg_match('/^(isitma|isitma (ucreti|bedeli|fiyati|farki))$/', $title) === 1;
    }

    /**
     * /api PriceImport ciktisindaki isitmaEkstra (IsitmaEkstra::takvimdenAktar) -> ekrandaki isitma tablolari.
     * $from (yyyy-mm-dd) verilirse kaldirilan satirlar o gunden baslatilir: onceki gunler sitede kalir.
     *
     * @param mixed $plan
     * @return array<string,mixed>|null
     */
    public static function planView($plan, string $from = ''): ?array
    {
        if (!is_array($plan)) {
            return null;
        }
        $map = static function ($row) use ($from): array {
            return [
                'title' => (string) ($row['title'] ?? 'Havuz Isıtma'),
                'startDate' => max($from, (string) ($row['start_date'] ?? '')),
                'endDate' => (string) ($row['end_date'] ?? ''),
                'amount' => (float) ($row['amount'] ?? 0),
                'currency' => (string) ($row['doviz'] ?? ''),
                'perStay' => (int) ($row['Type'] ?? 0) === 1,
                'optional' => (string) ($row['IsOptional'] ?? '1') !== '0',
            ];
        };

        return [
            'inCalendar' => !empty($plan['takvimde']),
            'incoming' => array_map($map, array_values((array) ($plan['eklenecek'] ?? []))),
            'toDelete' => array_map($map, array_values((array) ($plan['silinecek'] ?? []))),
            'calendar' => array_map($map, array_values((array) ($plan['gelen'] ?? []))),
            'error' => isset($plan['hata']) ? (string) $plan['hata'] : null,
        ];
    }

    /**
     * Diger dillerin baslik kolonlari (title_s2 ...): api/config.php IsitmaEkstraBasliklar, orn. ["_s2" => "Pool Heating Fee"].
     *
     * @return array<string,string> kolon => baslik
     */
    public static function translatedTitles(): array
    {
        $titles = defined('IsitmaEkstraBasliklar') ? constant('IsitmaEkstraBasliklar') : [];
        $result = [];
        foreach (is_array($titles) ? $titles : [] as $suffix => $title) {
            if (preg_match('/^_s\d+$/', (string) $suffix) === 1) {
                $result['title' . $suffix] = (string) $title;
            }
        }

        return $result;
    }
}
