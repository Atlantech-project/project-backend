<?php

namespace App\Modules\Baplie\Support;

use App\Modules\MasterData\Support\ImoNumber;
use DateTimeImmutable;

/**
 * The two header values of a BAPLIE file the auto-match needs (P3-H2): the vessel's IMO number (`TDT+20`) and the
 * estimated arrival (`DTM+132`). Nothing else is read; parsing and validating the file is the EDI worker's job.
 *
 * `eta` is the local time written in the file, `Y-m-d H:i`, without a time zone.
 */
final class BaplieHeader
{
    /** The header comes first; the stowage that follows is not read. */
    private const int HEADER_BYTES = 65536;

    private const array DATE_FORMATS = ['203' => 'YmdHi', '201' => 'ymdHi'];

    private function __construct(
        public readonly ?string $imoNumber,
        public readonly ?string $eta,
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
        $eta = null;

        foreach (self::split($content, $terminator, $release) as $segment) {
            $elements = self::split(ltrim($segment), $element, $release);
            $tag = $elements[0];

            if ($tag === 'EQD' || ($tag === 'LOC' && ($elements[1] ?? '') === '147')) {
                break;
            }

            if ($tag === 'TDT' && ($elements[1] ?? '') === '20') {
                $imoNumber ??= self::imoNumber(self::split($elements[8] ?? '', $component, $release));
            }

            if ($tag === 'DTM') {
                $eta ??= self::estimatedArrival(self::split($elements[1] ?? '', $component, $release));
            }
        }

        return new self($imoNumber, $eta);
    }

    /**
     * The transport identification: the number, its code list (empty or `146` for IMO; `103` is a call sign), …
     *
     * @param  list<string>  $parts
     */
    private static function imoNumber(array $parts): ?string
    {
        $number = $parts[0] ?? '';

        if (! in_array($parts[1] ?? '', ['', '146'], true) || ! ImoNumber::isValid($number)) {
            return null;
        }

        return $number;
    }

    /**
     * @param  list<string>  $parts  Qualifier, value, format.
     */
    private static function estimatedArrival(array $parts): ?string
    {
        $format = self::DATE_FORMATS[$parts[2] ?? ''] ?? null;

        if (($parts[0] ?? '') !== '132' || $format === null) {
            return null;
        }

        $date = DateTimeImmutable::createFromFormat('!'.$format, $parts[1] ?? '');

        // Rejects an impossible date that PHP would roll over, such as month 13.
        return $date !== false && $date->format($format) === $parts[1] ? $date->format('Y-m-d H:i') : null;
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
