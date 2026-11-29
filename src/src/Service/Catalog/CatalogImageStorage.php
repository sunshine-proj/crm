<?php

namespace App\Service\Catalog;

use App\Entity\StoredFile;
use App\Service\Dms\ClamAvScanner;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/**
 * Pictures of catalog items: JPEG, PNG or WebP detected from the content, at most 5 MB, scanned by ClamAvScanner when
 * scanning is configured, and stored under server-generated names below var/project-documents (covered by backup).
 */
final class CatalogImageStorage
{
    public const MAX_BYTES = 5242880;
    public const ALLOWED_MIME_TYPES = ['image/jpeg', 'image/png', 'image/webp'];

    public function __construct(
        #[Autowire('%app.catalog_storage_dir%')] private readonly string $directory,
        private readonly ClamAvScanner $scanner,
        #[Autowire(service: 'monolog.logger.audit')] private readonly LoggerInterface $auditLogger,
    ) {
    }

    public function store(UploadedFile $file): StoredFile
    {
        $size = $file->isValid() ? $file->getSize() : false;
        if ($size === false || $size < 1 || $size > self::MAX_BYTES) {
            throw new \InvalidArgumentException('A picture is between 1 byte and 5 MB.');
        }
        $detected = (new \finfo(\FILEINFO_MIME_TYPE))->file($file->getPathname());
        if (!is_string($detected) || !in_array($detected, self::ALLOWED_MIME_TYPES, true)) {
            throw new \InvalidArgumentException('Pictures must be JPEG, PNG or WebP.');
        }
        $hash = (string) hash_file('sha256', $file->getPathname());
        if ($this->scanner->isEnabled()) {
            $signature = $this->scanner->scan($file->getPathname());
            if ($signature !== null) {
                $this->auditLogger->warning('Infected catalog picture refused.', ['signature' => $signature, 'sha256' => $hash]);
                throw new \InvalidArgumentException(sprintf('The picture was refused: the virus scanner found %s.', $signature));
            }
        }
        if (!is_dir($this->directory) && !mkdir($this->directory, 0700, true) && !is_dir($this->directory)) {
            throw new \RuntimeException('Unable to prepare catalog picture storage.');
        }
        $storedName = bin2hex(random_bytes(24));
        $file->move($this->directory, $storedName);
        $name = trim(mb_substr(basename(str_replace('\\', '/', $file->getClientOriginalName())), 0, 255));

        return new StoredFile($storedName, $name === '' ? 'picture' : $name, $detected, $size, $hash);
    }

    public function path(string $storedName): string
    {
        if (preg_match('/^[a-f0-9]{48}$/D', $storedName) !== 1) {
            throw new \InvalidArgumentException('Invalid stored picture identifier.');
        }

        return $this->directory.'/'.$storedName;
    }

    /** Removes the file; call it only after the transaction that deleted its row has committed. */
    public function delete(string $storedName): void
    {
        $path = $this->path($storedName);
        if (is_file($path) && !unlink($path)) {
            throw new \RuntimeException('Unable to remove a catalog picture from storage.');
        }
    }
}
