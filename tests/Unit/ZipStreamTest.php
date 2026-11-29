<?php

declare(strict_types=1);

use Grazulex\ShareLink\Support\ZipStream;
use Tests\Support\ZipReader;

function zipToString(Closure $build, ?bool $deflate = null): string
{
    $buffer = '';
    $zip = new ZipStream(function (string $bytes) use (&$buffer): void {
        $buffer .= $bytes;
    }, $deflate);
    $build($zip);
    $zip->finish();

    return $buffer;
}

it('writes a readable archive with deflated entries', function (): void {
    $payload = str_repeat("binary \x00\xFF data ", 5000);

    $zip = zipToString(function (ZipStream $zip) use ($payload): void {
        $zip->addString('a.txt', 'hello');
        $zip->addString('dir/b.bin', $payload);
    });

    $entries = ZipReader::entries($zip);

    expect(array_keys($entries))->toBe(['a.txt', 'dir/b.bin'])
        ->and($entries['a.txt']['data'])->toBe('hello')
        ->and($entries['dir/b.bin']['data'])->toBe($payload)
        ->and($entries['dir/b.bin']['crc'])->toBe(crc32($payload))
        ->and($entries['a.txt']['flags'] & 0x0008)->toBe(0x0008);

    if (function_exists('deflate_init')) {
        expect($entries['dir/b.bin']['method'])->toBe(8)
            ->and(mb_strlen($zip, '8bit'))->toBeLessThan(mb_strlen($payload, '8bit'));
    }
});

it('stores entries without compression when deflate is disabled', function (): void {
    $zip = zipToString(function (ZipStream $zip): void {
        $zip->addString('plain.txt', 'stored content');
    }, false);

    $entries = ZipReader::entries($zip);

    expect($entries['plain.txt']['method'])->toBe(0)
        ->and($entries['plain.txt']['data'])->toBe('stored content');
});

it('writes zip64 records for entries of unknown size', function (): void {
    $stream = fopen('php://memory', 'w+b');
    fwrite($stream, 'streamed without size');
    rewind($stream);

    $zip = zipToString(function (ZipStream $zip) use ($stream): void {
        $zip->addStream('unknown.txt', $stream);
    });
    fclose($stream);

    $entries = ZipReader::entries($zip);

    expect($entries['unknown.txt']['zip64'])->toBeTrue()
        ->and($entries['unknown.txt']['data'])->toBe('streamed without size');
});

it('makes duplicate entry names unique and sanitizes paths', function (): void {
    $zip = zipToString(function (ZipStream $zip): void {
        expect($zip->addString('report.pdf', '1'))->toBe('report.pdf')
            ->and($zip->addString('report.pdf', '2'))->toBe('report (2).pdf')
            ->and($zip->addString('../../etc/passwd', '3'))->toBe('etc/passwd')
            ->and($zip->addString('C:\\docs\\.\\note', '4'))->toBe('C:/docs/note')
            ->and($zip->addString('C:/docs/note', '5'))->toBe('C:/docs/note (2)');
    });

    expect(array_keys(ZipReader::entries($zip)))
        ->toBe(['report.pdf', 'report (2).pdf', 'etc/passwd', 'C:/docs/note', 'C:/docs/note (2)']);
});

it('falls back to a generic entry name', function (): void {
    expect(ZipStream::sanitizeName('/../'))->toBe('file');
});

it('produces a valid empty archive', function (): void {
    $zip = zipToString(fn (ZipStream $zip): null => null);

    expect(mb_strlen($zip, '8bit'))->toBe(22)
        ->and(ZipReader::entries($zip))->toBe([]);
});

it('refuses entries once the archive is finished', function (): void {
    $zip = new ZipStream(fn (string $bytes): null => null);
    $zip->finish();
    $zip->addString('late.txt', 'too late');
})->throws(LogicException::class, 'The archive has already been finished.');

it('is readable by ZipArchive when available', function (): void {
    if (! class_exists(ZipArchive::class)) {
        $this->markTestSkipped('ext-zip is not installed.');
    }

    $zip = zipToString(function (ZipStream $zip): void {
        $zip->addString('one.txt', 'first');
        $zip->addString('two.txt', str_repeat('second', 1000));
    });

    $tmp = tempnam(sys_get_temp_dir(), 'slz');
    file_put_contents($tmp, $zip);

    $archive = new ZipArchive();
    expect($archive->open($tmp))->toBeTrue()
        ->and($archive->numFiles)->toBe(2)
        ->and($archive->getFromName('one.txt'))->toBe('first')
        ->and($archive->getFromName('two.txt'))->toBe(str_repeat('second', 1000));
    $archive->close();

    @unlink($tmp);
});
