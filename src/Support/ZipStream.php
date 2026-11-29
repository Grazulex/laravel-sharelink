<?php

declare(strict_types=1);

namespace Grazulex\ShareLink\Support;

use Closure;
use DeflateContext;
use InvalidArgumentException;
use LogicException;
use RuntimeException;

/**
 * Minimal streaming ZIP writer.
 *
 * Entries are written straight to the output as they are read (no temporary
 * file, no full buffering): sizes and CRC32 are emitted in data descriptors
 * after each entry. Entries are deflated when the zlib extension is available
 * and stored otherwise. ZIP64 records are written when an entry or the
 * archive exceeds the classic 4 GiB / 65535 entries limits.
 */
class ZipStream
{
    public const int CHUNK_SIZE = 65536;

    /** Archive name used when a files share link does not define one. */
    public const string DEFAULT_ARCHIVE_NAME = 'files.zip';

    private const int METHOD_STORE = 0;

    private const int METHOD_DEFLATE = 8;

    /** Bit 3: sizes and CRC in a data descriptor; bit 11: UTF-8 entry names. */
    private const int FLAGS = 0x0008 | 0x0800;

    private const int MAX_32 = 0xFFFFFFFF;

    private const int MAX_16 = 0xFFFF;

    /** Entries whose declared size is above this threshold are written as ZIP64. */
    private const int ZIP64_THRESHOLD = 0xF0000000;

    /** Regular file, mode 0644, in the upper 16 bits of the external attributes. */
    private const int EXTERNAL_ATTRIBUTES = 0100644 << 16;

    /** @var Closure(string): void */
    private Closure $output;

    private bool $deflate;

    private int $offset = 0;

    private bool $finished = false;

    /** @var array<string, true> */
    private array $usedNames = [];

    /**
     * @var list<array{name: string, method: int, time: int, date: int, crc: int, compressed: int, uncompressed: int, offset: int, zip64: bool}>
     */
    private array $entries = [];

    /**
     * @param  (Closure(string): void)|null  $output  Receives the archive bytes (defaults to echo)
     * @param  bool|null  $deflate  Compress entries (defaults to true when zlib is available)
     */
    public function __construct(?Closure $output = null, ?bool $deflate = null)
    {
        $this->output = $output ?? static function (string $bytes): void {
            echo $bytes;
        };
        $this->deflate = ($deflate ?? true) && function_exists('deflate_init');
    }

    /**
     * Normalize an entry name: forward slashes, no leading slash, no "." or ".." segments.
     */
    public static function sanitizeName(string $name): string
    {
        $name = str_replace('\\', '/', $name);
        $name = (string) preg_replace('/[\x00-\x1F\x7F]/', '', $name);
        $segments = array_filter(
            explode('/', $name),
            static fn (string $segment): bool => ! in_array($segment, ['', '.', '..'], true),
        );

        $clean = implode('/', $segments);

        return $clean === '' ? 'file' : $clean;
    }

    /**
     * Total number of bytes written so far.
     */
    public function bytesWritten(): int
    {
        return $this->offset;
    }

    /**
     * Add an entry read from a stream. The stream is read to its end but not closed.
     *
     * @param  resource  $stream
     * @param  int|null  $size  Expected uncompressed size when known (used to pick ZIP64)
     * @param  int|null  $modifiedAt  Unix timestamp of the entry (defaults to now)
     * @return string The name actually used in the archive (made unique when needed)
     */
    public function addStream(string $name, $stream, ?int $size = null, ?int $modifiedAt = null): string
    {
        if ($this->finished) {
            throw new LogicException('The archive has already been finished.');
        }

        if (! is_resource($stream)) {
            throw new InvalidArgumentException('ZIP entry source must be a readable stream resource.');
        }

        $name = $this->uniqueName(self::sanitizeName($name));
        $zip64 = $size === null || $size >= self::ZIP64_THRESHOLD;
        $method = $this->deflate ? self::METHOD_DEFLATE : self::METHOD_STORE;
        [$time, $date] = $this->dosTime($modifiedAt ?? time());
        $version = $zip64 ? 45 : 20;
        $offset = $this->offset;
        $extra = $zip64 ? pack('vvPP', 0x0001, 16, 0, 0) : '';

        $this->write(pack(
            'VvvvvvVVVvv',
            0x04034B50,
            $version,
            self::FLAGS,
            $method,
            $time,
            $date,
            0,
            $zip64 ? self::MAX_32 : 0,
            $zip64 ? self::MAX_32 : 0,
            $this->byteLength($name),
            $this->byteLength($extra),
        ).$name.$extra);

        $hash = hash_init('crc32b');
        $deflater = null;
        if ($method === self::METHOD_DEFLATE) {
            $deflater = deflate_init(ZLIB_ENCODING_RAW, ['level' => 6]);
            if ($deflater === false) {
                throw new RuntimeException('Unable to initialize the deflate compressor.');
            }
        }

        $uncompressed = 0;
        $compressed = 0;
        while (! feof($stream)) {
            $chunk = fread($stream, self::CHUNK_SIZE);
            if ($chunk === false) {
                throw new RuntimeException('Unable to read the source of ZIP entry "'.$name.'".');
            }
            if ($chunk === '') {
                continue;
            }

            hash_update($hash, $chunk);
            $uncompressed += $this->byteLength($chunk);
            $out = $deflater instanceof DeflateContext ? deflate_add($deflater, $chunk, ZLIB_NO_FLUSH) : $chunk;
            if ($out === false) {
                throw new RuntimeException('Unable to compress ZIP entry "'.$name.'".');
            }
            if ($out !== '') {
                $compressed += $this->byteLength($out);
                $this->write($out);
            }
        }

        if ($deflater instanceof DeflateContext) {
            $out = deflate_add($deflater, '', ZLIB_FINISH);
            if ($out === false) {
                throw new RuntimeException('Unable to compress ZIP entry "'.$name.'".');
            }
            $compressed += $this->byteLength($out);
            $this->write($out);
        }

        if (! $zip64 && ($compressed >= self::MAX_32 || $uncompressed >= self::MAX_32)) {
            throw new RuntimeException('ZIP entry "'.$name.'" is larger than its declared size.');
        }

        $crc = (int) hexdec(hash_final($hash));

        $this->write($zip64
            ? pack('VVPP', 0x08074B50, $crc, $compressed, $uncompressed)
            : pack('VVVV', 0x08074B50, $crc, $compressed, $uncompressed));

        $this->entries[] = [
            'name' => $name,
            'method' => $method,
            'time' => $time,
            'date' => $date,
            'crc' => $crc,
            'compressed' => $compressed,
            'uncompressed' => $uncompressed,
            'offset' => $offset,
            'zip64' => $zip64,
        ];

        return $name;
    }

    /**
     * Add an entry from an in-memory string.
     */
    public function addString(string $name, string $contents, ?int $modifiedAt = null): string
    {
        $stream = fopen('php://memory', 'w+b');
        if ($stream === false) {
            throw new RuntimeException('Unable to open a memory stream.');
        }

        try {
            fwrite($stream, $contents);
            rewind($stream);

            return $this->addStream($name, $stream, $this->byteLength($contents), $modifiedAt);
        } finally {
            fclose($stream);
        }
    }

    /**
     * Write the central directory and close the archive.
     */
    public function finish(): void
    {
        if ($this->finished) {
            return;
        }

        $this->finished = true;
        $directoryOffset = $this->offset;

        foreach ($this->entries as $entry) {
            $zip64 = $entry['zip64']
                || $entry['compressed'] >= self::MAX_32
                || $entry['uncompressed'] >= self::MAX_32
                || $entry['offset'] >= self::MAX_32;
            $extra = $zip64 ? pack('vvPPP', 0x0001, 24, $entry['uncompressed'], $entry['compressed'], $entry['offset']) : '';
            $version = $zip64 ? 45 : 20;

            $this->write(pack(
                'VvvvvvvVVVvvvvvVV',
                0x02014B50,
                (3 << 8) | 45,
                $version,
                self::FLAGS,
                $entry['method'],
                $entry['time'],
                $entry['date'],
                $entry['crc'],
                $zip64 ? self::MAX_32 : $entry['compressed'],
                $zip64 ? self::MAX_32 : $entry['uncompressed'],
                $this->byteLength($entry['name']),
                $this->byteLength($extra),
                0,
                0,
                0,
                self::EXTERNAL_ATTRIBUTES,
                $zip64 ? self::MAX_32 : $entry['offset'],
            ).$entry['name'].$extra);
        }

        $directorySize = $this->offset - $directoryOffset;
        $count = count($this->entries);

        if ($count >= self::MAX_16 || $directorySize >= self::MAX_32 || $directoryOffset >= self::MAX_32) {
            $recordOffset = $this->offset;
            $this->write(pack('VPvvVVPPPP', 0x06064B50, 44, (3 << 8) | 45, 45, 0, 0, $count, $count, $directorySize, $directoryOffset));
            $this->write(pack('VVPV', 0x07064B50, 0, $recordOffset, 1));
        }

        $this->write(pack(
            'VvvvvVVv',
            0x06054B50,
            0,
            0,
            min($count, self::MAX_16),
            min($count, self::MAX_16),
            min($directorySize, self::MAX_32),
            min($directoryOffset, self::MAX_32),
            0,
        ));
    }

    /**
     * Byte length of a binary string (independent of any multibyte handling).
     */
    private function byteLength(string $bytes): int
    {
        return mb_strlen($bytes, '8bit');
    }

    /**
     * @return array{0: int, 1: int} MS-DOS time and date
     */
    private function dosTime(int $timestamp): array
    {
        $parts = getdate($timestamp);
        if ($parts['year'] < 1980) {
            return [0, (1 << 5) | 1];
        }

        $year = min($parts['year'], 2107) - 1980;
        $time = ($parts['hours'] << 11) | ($parts['minutes'] << 5) | intdiv($parts['seconds'], 2);
        $date = ($year << 9) | ($parts['mon'] << 5) | $parts['mday'];

        return [$time, $date];
    }

    private function uniqueName(string $name): string
    {
        $candidate = $name;
        $counter = 1;
        while (isset($this->usedNames[$candidate])) {
            $counter++;
            $dot = mb_strrpos($name, '.');
            $slash = mb_strrpos($name, '/');
            $hasExtension = $dot !== false && $dot > 0 && ($slash === false || $dot > $slash + 1);
            $candidate = $hasExtension
                ? mb_substr($name, 0, $dot).' ('.$counter.')'.mb_substr($name, $dot)
                : $name.' ('.$counter.')';
        }

        $this->usedNames[$candidate] = true;

        return $candidate;
    }

    private function write(string $bytes): void
    {
        if ($bytes === '') {
            return;
        }

        ($this->output)($bytes);
        $this->offset += $this->byteLength($bytes);
    }
}
