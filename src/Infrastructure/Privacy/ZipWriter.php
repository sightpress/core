<?php

declare(strict_types=1);

namespace SightPress\Core\Infrastructure\Privacy;

use DateTimeImmutable;

/**
 * Writes a ZIP file in memory (GD-3, *Download your data*), with each file deflated. Plain PHP and zlib, so it needs
 * no `zip` extension. File names are UTF-8.
 */
final class ZipWriter
{
    private string $data = '';

    private string $directory = '';

    private int $count = 0;

    public function add(string $name, string $contents, DateTimeImmutable $modified): void
    {
        $deflated = (string) gzdeflate($contents, 6);
        $crc = crc32($contents);
        $time = ((int) $modified->format('G') << 11) | ((int) $modified->format('i') << 5) | intdiv((int) $modified->format('s'), 2);
        $date = (((int) $modified->format('Y') - 1980) << 9) | ((int) $modified->format('n') << 5) | (int) $modified->format('j');
        $offset = strlen($this->data);
        $utf8 = 0x0800;
        $this->data .= pack('VvvvvvVVVvv', 0x04034b50, 20, $utf8, 8, $time, $date, $crc, strlen($deflated), strlen($contents), strlen($name), 0) . $name . $deflated;
        $this->directory .= pack('VvvvvvvVVVvvvvvVV', 0x02014b50, 20, 20, $utf8, 8, $time, $date, $crc, strlen($deflated), strlen($contents), strlen($name), 0, 0, 0, 0, 0, $offset) . $name;
        ++$this->count;
    }

    public function bytes(): string
    {
        return $this->data . $this->directory . pack('VvvvvVVv', 0x06054b50, 0, 0, $this->count, $this->count, strlen($this->directory), strlen($this->data), 0);
    }
}
