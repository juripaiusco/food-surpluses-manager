<?php

namespace App\Services;

/**
 * Validazione formale del Codice Fiscale.
 *
 * Stessa logica di NigroSimone\CodiceFiscale (formato, carattere di controllo,
 * data di nascita) ma SENZA la regola "sostituzioni per omocodia contigue da
 * destra": l'Agenzia delle Entrate ha emesso codici reali che non la rispettano
 * (es. LMNBLL63A01Z3P0P, codice catastale Z3P0 → Z330), quindi ogni posizione
 * numerica viene decodificata in modo indipendente.
 */
class CodiceFiscaleValidator
{
    private const REGEX =
        '/^[A-Z]{6}[0-9LMNPQRSTUV]{2}[ABCDEHLMPRST][0-9LMNPQRSTUV]{2}[A-ILMZ][0-9LMNPQRSTUV]{3}[A-Z]$/';

    private const OMOCODIA = [
        'L' => '0', 'M' => '1', 'N' => '2', 'P' => '3', 'Q' => '4',
        'R' => '5', 'S' => '6', 'T' => '7', 'U' => '8', 'V' => '9',
    ];

    private const POSIZIONI_OMOCODIA = [6, 7, 9, 10, 12, 13, 14];

    private const PARI = [
        '0' => 0, '1' => 1, '2' => 2, '3' => 3, '4' => 4, '5' => 5, '6' => 6, '7' => 7, '8' => 8, '9' => 9,
        'A' => 0, 'B' => 1, 'C' => 2, 'D' => 3, 'E' => 4, 'F' => 5, 'G' => 6, 'H' => 7, 'I' => 8, 'J' => 9,
        'K' => 10, 'L' => 11, 'M' => 12, 'N' => 13, 'O' => 14, 'P' => 15, 'Q' => 16, 'R' => 17, 'S' => 18,
        'T' => 19, 'U' => 20, 'V' => 21, 'W' => 22, 'X' => 23, 'Y' => 24, 'Z' => 25,
    ];

    private const DISPARI = [
        '0' => 1, '1' => 0, '2' => 5, '3' => 7, '4' => 9, '5' => 13, '6' => 15, '7' => 17, '8' => 19, '9' => 21,
        'A' => 1, 'B' => 0, 'C' => 5, 'D' => 7, 'E' => 9, 'F' => 13, 'G' => 15, 'H' => 17, 'I' => 19, 'J' => 21,
        'K' => 2, 'L' => 4, 'M' => 18, 'N' => 20, 'O' => 11, 'P' => 3, 'Q' => 6, 'R' => 8, 'S' => 12,
        'T' => 14, 'U' => 16, 'V' => 10, 'W' => 22, 'X' => 25, 'Y' => 24, 'Z' => 23,
    ];

    private const MESI = [
        'A' => 31, 'B' => 29, 'C' => 31, 'D' => 30, 'E' => 31, 'H' => 30,
        'L' => 31, 'M' => 31, 'P' => 30, 'R' => 31, 'S' => 30, 'T' => 31,
    ];

    public static function valida(string $cf): bool
    {
        $cf = strtoupper(trim($cf));

        if (strlen($cf) !== 16 || !preg_match(self::REGEX, $cf)) {
            return false;
        }

        // Carattere di controllo, calcolato sulla forma omocodica
        $somma = 0;
        for ($i = 0; $i < 15; $i++) {
            $somma += ($i % 2 === 0) ? self::DISPARI[$cf[$i]] : self::PARI[$cf[$i]];
        }
        if (chr(ord('A') + $somma % 26) !== $cf[15]) {
            return false;
        }

        // Decodifica omocodia, posizione per posizione
        $norm = $cf;
        foreach (self::POSIZIONI_OMOCODIA as $pos) {
            if (isset(self::OMOCODIA[$norm[$pos]])) {
                $norm[$pos] = self::OMOCODIA[$norm[$pos]];
            }
        }

        // Giorno compatibile con il mese (donne: +40)
        $giorno = (int) substr($norm, 9, 2);
        if ($giorno > 40) {
            $giorno -= 40;
        }

        return $giorno >= 1 && $giorno <= self::MESI[$norm[8]];
    }
}
