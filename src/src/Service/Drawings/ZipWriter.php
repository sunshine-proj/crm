<?php

namespace App\Service\Drawings;

/**
 * Minimal ZIP writer (stored entries, no compression) for export bundles, so no zip extension is needed. Names are
 * sanitised to plain relative paths; entries are limited to 4 GB each (no ZIP64), which the 10 MB upload limit
 * keeps far away.
 */
final class ZipWriter
{
    /** @var list<array{name: string, crc: int, size: int, offset: int, time: int, date: int}> */
    private array $entries = [];
    private string $data = '';

    /** Adds an entry and returns the name it was stored under (made unique). */
    public function add(string $name, string $content, \DateTimeImmutable $modified): string
    {
        $name = $this->safeName($name);
        $time = ($modified->format('G') << 11) | ((int) $modified->format('i') << 5) | intdiv((int) $modified->format('s'), 2);
        $date = ((max(1980, (int) $modified->format('Y')) - 1980) << 9) | ((int) $modified->format('n') << 5) | (int) $modified->format('j');
        $crc = crc32($content);
        $size = strlen($content);
        $offset = strlen($this->data);
        // Local file header: version 2.0, UTF-8 names (bit 11), stored (method 0).
        $this->data .= pack('VvvvvvVVVvv', 0x04034B50, 20, 0x0800, 0, $time, $date, $crc, $size, $size, strlen($name), 0).$name.$content;
        $this->entries[] = ['name' => $name, 'crc' => $crc, 'size' => $size, 'offset' => $offset, 'time' => $time, 'date' => $date];

        return $name;
    }

    public function finish(): string
    {
        $directory = '';
        foreach ($this->entries as $entry) {
            $directory .= pack('VvvvvvvVVVvvvvvVV', 0x02014B50, 20, 20, 0x0800, 0, $entry['time'], $entry['date'], $entry['crc'], $entry['size'], $entry['size'], strlen($entry['name']), 0, 0, 0, 0, 0, $entry['offset']).$entry['name'];
        }
        $end = pack('VvvvvVVv', 0x06054B50, 0, 0, count($this->entries), count($this->entries), strlen($directory), strlen($this->data), 0);

        return $this->data.$directory.$end;
    }

    /** @return list<string> names added so far */
    public function names(): array
    {
        return array_column($this->entries, 'name');
    }

    private function safeName(string $name): string
    {
        $parts = array_filter(explode('/', str_replace('\\', '/', $name)), static fn (string $part): bool => $part !== '' && $part !== '.' && $part !== '..');
        $clean = implode('/', array_map(static fn (string $part): string => preg_replace('/[^\pL\pN ._()+-]/u', '_', $part) ?? '_', $parts));
        if ($clean === '') {
            throw new \InvalidArgumentException('An archive entry needs a name.');
        }
        $base = $clean;
        for ($copy = 2; in_array($clean, $this->names(), true); ++$copy) {
            $dot = strrpos($base, '.');
            $clean = $dot === false ? $base.' ('.$copy.')' : substr($base, 0, $dot).' ('.$copy.')'.substr($base, $dot);
        }

        return $clean;
    }
}
