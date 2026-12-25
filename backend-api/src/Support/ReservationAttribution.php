<?php

declare(strict_types=1);

namespace App\Support;

use PDO;

/*
 * Rezervasyonun geldiği reklam (dbo.ReservationAttribution: UTM, gclid...). Kaydı sitenin ön yüz API'si yazar.
 * Tablo her sitede yoktur; yoksa null döner.
 */
final class ReservationAttribution
{
    const TABLE = 'dbo.ReservationAttribution';

    /** Dönen alan => tablo kolonu */
    const FIELDS = [
        'gclid' => 'Gclid',
        'gbraid' => 'Gbraid',
        'wbraid' => 'Wbraid',
        'fbclid' => 'Fbclid',
        'utm_source' => 'UtmSource',
        'utm_medium' => 'UtmMedium',
        'utm_campaign' => 'UtmCampaign',
        'utm_term' => 'UtmTerm',
        'utm_content' => 'UtmContent',
        'landing_page' => 'LandingPage',
        'referrer' => 'Referrer',
    ];

    public static function available(PDO $pdo): bool
    {
        $columns = SchemaColumns::columns($pdo, self::TABLE);
        foreach (array_merge(['Id', 'KayitlarId'], array_values(self::FIELDS)) as $column) {
            if (!isset($columns[strtolower($column)])) {
                return false;
            }
        }

        return true;
    }

    /**
     * Rezervasyon detayı için reklam bilgisi; kayıt yoksa null.
     *
     * @return array<string,string|null>|null
     */
    public static function forReservation(PDO $pdo, int $reservationId): ?array
    {
        if (!self::available($pdo)) {
            return null;
        }
        $select = [];
        foreach (self::FIELDS as $field => $column) {
            $select[] = "[{$column}] AS [{$field}]";
        }
        $stmt = $pdo->prepare('SELECT TOP 1 ' . implode(', ', $select) . ' FROM ' . self::TABLE . ' WHERE KayitlarId = :id ORDER BY Id DESC');
        $stmt->bindValue(':id', $reservationId, PDO::PARAM_INT);
        $stmt->execute();
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row === false ? null : $row;
    }
}
