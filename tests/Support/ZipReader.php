<?php

declare(strict_types=1);

namespace Tests\Support;

use RuntimeException;

/**
 * Small ZIP parser used by the tests to check archives without ext-zip.
 */
final class ZipReader
{
    /**
     * Parse an archive and return its entries keyed by name.
     *
     * @return array<string, array{method: int, flags: int, crc: int, data: string, zip64: bool}>
     */
    public static function entries(string $zip): array
    {
        $length = mb_strlen($zip, '8bit');
        if ($length < 22) {
            throw new RuntimeException('Archive is too short.');
        }

        $eocd = unpack('Vsig/vdisk/vcddisk/ventries/vtotal/Vsize/Voffset/vclen', $zip, $length - 22);
        if ($eocd === false || $eocd['sig'] !== 0x06054B50) {
            throw new RuntimeException('End of central directory not found.');
        }

        $total = $eocd['total'];
        $offset = $eocd['offset'];
        if ($total === 0xFFFF || $offset === 0xFFFFFFFF) {
            $locator = unpack('Vsig/Vdisk/Poffset/Vdisks', $zip, $length - 22 - 20);
            if ($locator === false || $locator['sig'] !== 0x07064B50) {
                throw new RuntimeException('ZIP64 locator not found.');
            }
            $record = unpack('Vsig/Psize/vmade/vneeded/Vdisk/Vcddisk/Pentries/Ptotal/Pcdsize/Pcdoffset', $zip, $locator['offset']);
            if ($record === false || $record['sig'] !== 0x06064B50) {
                throw new RuntimeException('ZIP64 end of central directory not found.');
            }
            $total = $record['total'];
            $offset = $record['cdoffset'];
        }

        $entries = [];
        for ($i = 0; $i < $total; $i++) {
            $central = unpack('Vsig/vmade/vneeded/vflags/vmethod/vtime/vdate/Vcrc/Vcomp/Vuncomp/vnlen/vxlen/vclen/vdisk/vint/Vext/Voffset', $zip, $offset);
            if ($central === false || $central['sig'] !== 0x02014B50) {
                throw new RuntimeException('Central directory header expected at offset '.$offset.'.');
            }

            $name = mb_substr($zip, $offset + 46, $central['nlen'], '8bit');
            $extra = mb_substr($zip, $offset + 46 + $central['nlen'], $central['xlen'], '8bit');
            $compressed = $central['comp'];
            $localOffset = $central['offset'];
            $zip64 = false;

            if ($compressed === 0xFFFFFFFF || $localOffset === 0xFFFFFFFF) {
                $field = unpack('vid/vsize/Puncomp/Pcomp/Poffset', $extra);
                if ($field === false || $field['id'] !== 0x0001) {
                    throw new RuntimeException('ZIP64 extra field expected for "'.$name.'".');
                }
                $compressed = $field['comp'];
                $localOffset = $field['offset'];
                $zip64 = true;
            }

            $local = unpack('Vsig/vver/vflags/vmethod/vtime/vdate/Vcrc/Vcomp/Vuncomp/vnlen/vxlen', $zip, $localOffset);
            if ($local === false || $local['sig'] !== 0x04034B50) {
                throw new RuntimeException('Local file header expected for "'.$name.'".');
            }

            $dataOffset = $localOffset + 30 + $local['nlen'] + $local['xlen'];
            $raw = mb_substr($zip, $dataOffset, $compressed, '8bit');

            $descriptor = unpack('Vsig', $zip, $dataOffset + $compressed);
            if ($descriptor === false || $descriptor['sig'] !== 0x08074B50) {
                throw new RuntimeException('Data descriptor expected for "'.$name.'".');
            }

            $data = $central['method'] === 8 ? gzinflate($raw) : $raw;
            if (! is_string($data)) {
                throw new RuntimeException('Unable to inflate "'.$name.'".');
            }

            $entries[$name] = [
                'method' => $central['method'],
                'flags' => $central['flags'],
                'crc' => $central['crc'],
                'data' => $data,
                'zip64' => $zip64,
            ];

            $offset += 46 + $central['nlen'] + $central['xlen'] + $central['clen'];
        }

        return $entries;
    }
}
