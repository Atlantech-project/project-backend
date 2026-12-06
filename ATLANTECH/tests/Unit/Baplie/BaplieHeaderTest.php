<?php

use App\Modules\Baplie\Support\BaplieHeader;

/*
 * P3-H2 header reader (DEC-64): the vessel (IMO, else call sign) and the carrier voyages of a BAPLIE file.
 */

function readBaplieHeader(string $content): BaplieHeader
{
    $path = tempnam(sys_get_temp_dir(), 'baplie');
    file_put_contents($path, $content);

    try {
        return BaplieHeader::read($path);
    } finally {
        unlink($path);
    }
}

it('reads the IMO number whatever the code qualifier says', function (string $vesselId) {
    $header = readBaplieHeader("UNH+1+BAPLIE:D:95B:UN:SMDG22'TDT+20+001A+1++MSC:172:20+++{$vesselId}'");

    expect($header->imoNumber)->toBe('9811000')->and($header->callSign)->toBeNull();
})->with([
    'no qualifier' => ['9811000::11:MSC ALEXANDRIA'],
    '146 of 2.x' => ['9811000:146:11:MSC ALEXANDRIA'],
    'IMO of 3.x' => ['9811000:IMO:11:MSC ALEXANDRIA'],
    'an unexpected qualifier' => ['9811000:ZZZ:11:MSC ALEXANDRIA'],
]);

it('falls back to the call sign when the file has no valid IMO number', function (string $vesselId, ?string $callSign) {
    $header = readBaplieHeader("TDT+20+001A+1++MSC:172:20+++{$vesselId}'");

    expect($header->imoNumber)->toBeNull()->and($header->callSign)->toBe($callSign);
})->with([
    'qualifier 103 of 2.x' => ['DAAA:103:11:MSC ALEXANDRIA', 'DAAA'],
    'CALLSIGN of 3.x, lower case' => ['daaa:callsign:11:MSC ALEXANDRIA', 'DAAA'],
    'a wrong IMO check digit is no IMO number' => ['9811001:146:11:NAME', null],
    'a call sign that does not fit the column' => ['TOOLONGSIGNAL:103:11:NAME', null],
    'a placeholder' => ['UNKNOWN:103:11:NAME', null],
    'nothing usable' => [':103:11:NAME', null],
]);

it('collects the discharge voyage and every RFF+VON value, trimmed and upper-cased, without placeholders', function () {
    $header = readBaplieHeader("TDT+20+ 12w ++++++9811000::11'RFF+VON:12W'RFF+VON:Alt-7'RFF+XYZ:other'RFF+VON:UNKNOWN'");

    expect($header->voyages)->toBe(['12W', 'ALT-7']);
});

it('has no voyage when the file gives only placeholders', function (string $content) {
    expect(readBaplieHeader($content)->voyages)->toBe([]);
})->with([
    'unknown' => ["TDT+20+UNKNOWN++++++9811000::11'"],
    'empty' => ["TDT+20+++++++9811000::11'"],
    'no TDT' => ["UNH+1+BAPLIE:D:95B:UN:SMDG22'"],
]);

it('reads the header whatever the service characters, line breaks or released characters', function (string $content) {
    $header = readBaplieHeader($content);

    expect($header->imoNumber)->toBe('9811000')->and($header->voyages)->toBe(['12W']);
})->with([
    'with UNA and line breaks' => ["UNA:+.? '\nUNH+1+BAPLIE:D:95B:UN:SMDG22'\nTDT+20+12W+1++MSC:172:20+++9811000::11:MSC ALEXANDRIA'\n"],
    'a released quote in the name' => ["TDT+20+12W+++X+++9811000::11:SHIP?'S'"],
    'other service characters' => ['UNA|*.# ~TDT*20*12W***X***9811000||11~'],
]);

it('stops at the stowage and ignores a TDT that is not the main carriage', function () {
    $header = readBaplieHeader("TDT+10+OTHER+++X+++9074729::11'TDT+20+12W+++X+++9811000::11'LOC+147+0010282'TDT+20+LATE+++X+++9074729::11'");

    expect($header->imoNumber)->toBe('9811000')->and($header->voyages)->toBe(['12W']);
});
