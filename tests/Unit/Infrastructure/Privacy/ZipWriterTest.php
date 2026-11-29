<?php

declare(strict_types=1);

namespace SightPress\Core\Tests\Unit\Infrastructure\Privacy;

use DateTimeImmutable;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use SightPress\Core\Infrastructure\Privacy\Row;
use SightPress\Core\Infrastructure\Privacy\ZipWriter;

#[CoversClass(ZipWriter::class)]
#[\PHPUnit\Framework\Attributes\UsesClass(Row::class)]
final class ZipWriterTest extends TestCase
{
    public function testWritesAZipThatHoldsEachFileDeflated(): void
    {
        $zip = new ZipWriter();
        $zip->add('data.json', '{"a":1}', new DateTimeImmutable('2026-11-28 12:34:56'));
        $zip->add('data.html', str_repeat('<p>Olá</p>', 50), new DateTimeImmutable('2026-11-28 12:34:56'));

        self::assertSame(['data.json' => '{"a":1}', 'data.html' => str_repeat('<p>Olá</p>', 50)], self::read($zip->bytes()));
    }

    /**
     * Reads the central directory and each file, as an unzip tool does.
     *
     * @return array<string, string>
     */
    private static function read(string $zip): array
    {
        $end = strrpos($zip, pack('V', 0x06054b50));
        self::assertNotFalse($end);
        $info = unpack('Vsig/vdisk/vstart/vcount/vtotal/Vsize/Voffset/vcomment', substr($zip, $end, 22));
        self::assertIsArray($info);
        $files = [];
        $at = Row::int($info['offset']);
        for ($i = 0; $i < $info['total']; ++$i) {
            $entry = unpack('Vsig/vmade/vneed/vflags/vmethod/vtime/vdate/Vcrc/Vcsize/Vsize/vname/vextra/vcomment/vdisk/vinternal/Vexternal/Voffset', substr($zip, $at, 46));
            self::assertIsArray($entry);
            self::assertSame([0x02014b50, 8, 0x0800], [$entry['sig'], $entry['method'], $entry['flags']]);
            $name = substr($zip, $at + 46, Row::int($entry['name']));
            $local = unpack('Vsig/vneed/vflags/vmethod/vtime/vdate/Vcrc/Vcsize/Vsize/vname/vextra', substr($zip, Row::int($entry['offset']), 30));
            self::assertIsArray($local);
            self::assertSame(0x04034b50, $local['sig']);
            $contents = (string) gzinflate(substr($zip, Row::int($entry['offset']) + 30 + Row::int($local['name']), Row::int($entry['csize'])));
            self::assertSame($entry['crc'], crc32($contents));
            self::assertSame((12 << 11) | (34 << 5) | 28, $entry['time']);
            $files[$name] = $contents;
            $at += 46 + Row::int($entry['name']);
        }

        return $files;
    }
}
