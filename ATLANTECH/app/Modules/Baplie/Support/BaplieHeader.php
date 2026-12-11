<?php

namespace App\Modules\Baplie\Support;

use App\Modules\MasterData\Support\ImoNumber;

/**
 * What the auto-match needs from the header of a BAPLIE file (P3-H2, DEC-64): the vessel and the carrier's voyage. Nothing
 * else is read; parsing and validating the file is the EDI worker's job.
 *
 * - Vessel: `TDT+20`, the transport identification (C222, the eighth element). Any seven-digit number with a valid IMO
 *   check digit is the IMO number, whatever its code qualifier says (`146` in 2.x, `IMO` in 3.x). Without one, the call
 *   sign: qualifier `103` in 2.x or `CALLSIGN` in 3.x.
 * - Voyages: the discharge voyage of the same `TDT` (data element 8028, its third element) and every `RFF+VON` value.
 *
 * Values are compared after trimming and upper-casing; an empty value or a placeholder such as `UNKNOWN` is ignored.
 */
final class BaplieHeader
{
    /** The header comes first; the stowage that follows is not read. */
    private const int HEADER_BYTES = 65536;

    /** Values a sender writes when it does not know the voyage or the call sign. */
    private const array PLACEHOLDERS = ['UNKNOWN', 'UNK', 'N/A', 'NA', 'NIL', 'NONE', 'TBA', 'TBN', 'TBD'];

    private const array CALL_SIGN_QUALIFIERS = ['103', 'CALLSIGN'];

    /**
     * @param  list<string>  $voyages
     */
    private function __construct(
        public readonly ?string $imoNumber,
        public readonly ?string $callSign,
        public readonly array $voyages,
    ) {}

    public static function read(string $path): self
    {
        $content = (string) file_get_contents($path, false, null, 0, self::HEADER_BYTES);
        [$component, $element, $release, $terminator] = [':', '+', '?', "'"];

        // `UNA` names the service characters the file uses.
        if (str_starts_with($content, 'UNA') && strlen($content) >= 9) {
            [$component, $element, $release, $terminator] = [$content[3], $content[4], $content[6], $content[8]];
            $content = substr($content, 9);
        }

        $imoNumber = null;
        $callSign = null;
        $voyages = [];

        foreach (self::split($content, $terminator, $release) as $segment) {
            $elements = self::split(ltrim($segment), $element, $release);
            $tag = $elements[0];

            if ($tag === 'EQD' || ($tag === 'LOC' && ($elements[1] ?? '') === '147')) {
                break;
            }

            if ($tag === 'TDT' && ($elements[1] ?? '') === '20') {
                $parts = self::split($elements[8] ?? '', $component, $release);
                $imoNumber ??= self::imoNumber($parts);
                $callSign ??= self::callSign($parts);
                $voyages[] = self::clean($elements[2] ?? '');
            }

            if ($tag === 'RFF') {
                $reference = self::split($elements[1] ?? '', $component, $release);

                if (strtoupper(trim($reference[0] ?? '')) === 'VON') {
                    $voyages[] = self::clean($reference[1] ?? '');
                }
            }
        }

        return new self($imoNumber, $callSign, array_values(array_unique(array_filter($voyages))));
    }

    /**
     * @param  list<string>  $parts  Identification, code qualifier, code list agency, name.
     */
    private static function imoNumber(array $parts): ?string
    {
        $number = trim($parts[0] ?? '');

        return ImoNumber::isValid($number) ? $number : null;
    }

    /**
     * @param  list<string>  $parts
     */
    private static function callSign(array $parts): ?string
    {
        if (! in_array(strtoupper(trim($parts[1] ?? '')), self::CALL_SIGN_QUALIFIERS, true)) {
            return null;
        }

        $callSign = self::clean($parts[0] ?? '');

        // `vessels.call_sign` is VARCHAR(10).
        return $callSign !== null && preg_match('/\A[A-Z0-9]{2,10}\z/', $callSign) === 1 ? $callSign : null;
    }

    /**
     * Trimmed and upper-cased; null for an empty value or a placeholder.
     */
    private static function clean(string $value): ?string
    {
        $value = strtoupper(trim($value));

        return $value === '' || in_array($value, self::PLACEHOLDERS, true) ? null : $value;
    }

    /**
     * Split on a delimiter that is not preceded by the release character. The release character is removed only from the
     * delimiter it protects, so the pieces can be split again by the next level.
     *
     * @return list<string>
     */
    private static function split(string $value, string $delimiter, string $release): array
    {
        $pieces = [];
        $piece = '';
        $length = strlen($value);

        for ($i = 0; $i < $length; $i++) {
            if ($value[$i] === $release && $i + 1 < $length) {
                $next = $value[++$i];
                $piece .= $next === $delimiter ? $next : $release.$next;
            } elseif ($value[$i] === $delimiter) {
                $pieces[] = $piece;
                $piece = '';
            } else {
                $piece .= $value[$i];
            }
        }

        $pieces[] = $piece;

        return $pieces;
    }
}
