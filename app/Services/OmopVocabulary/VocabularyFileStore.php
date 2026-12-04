<?php

namespace App\Services\OmopVocabulary;

use Google\Cloud\Storage\StorageObject;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Spatie\GoogleCloudStorage\GoogleCloudStorageAdapter;

class VocabularyFileStore
{
    public const UPLOAD_CONTENT_TYPE = 'text/csv';

    private ?string $disk = null;

    public function forDisk(string $disk): static
    {
        $store = clone $this;
        $store->disk = $disk;

        return $store;
    }

    public function diskName(): string
    {
        return $this->disk ?? config('omop.imports.disk');
    }

    public function newPrefix(): string
    {
        return trim(config('omop.imports.path_prefix'), '/').'/'.Str::uuid();
    }

    public function supportsSignedUploads(): bool
    {
        return $this->filesystem() instanceof GoogleCloudStorageAdapter;
    }

    public function signedUploadUrl(string $path, \DateTimeInterface $expiresAt): string
    {
        return $this->gcsObject($path)->signedUrl($expiresAt, [
            'method' => 'PUT',
            'version' => 'v4',
            'contentType' => self::UPLOAD_CONTENT_TYPE,
        ]);
    }

    public function size(string $path): ?int
    {
        $filesystem = $this->filesystem();

        return $filesystem->exists($path) ? $filesystem->size($path) : null;
    }

    public function read(string $path, int $offset, int $length): string
    {
        if ($length <= 0) {
            return '';
        }

        if ($this->filesystem() instanceof GoogleCloudStorageAdapter) {
            return $this->gcsObject($path)->downloadAsString([
                'restOptions' => ['headers' => ['Range' => 'bytes='.$offset.'-'.($offset + $length - 1)]],
            ]);
        }

        $stream = $this->filesystem()->readStream($path);
        if ($stream === null) {
            throw new RuntimeException("Vocabulary file [{$path}] can't be read.");
        }

        try {
            fseek($stream, $offset);

            return (string) stream_get_contents($stream, $length);
        } finally {
            fclose($stream);
        }
    }

    public function putFile(string $path, string $localPath): void
    {
        $stream = fopen($localPath, 'r');

        try {
            $this->putStream($path, $stream);
        } finally {
            if (is_resource($stream)) {
                fclose($stream);
            }
        }
    }

    public function putStream(string $path, $stream): void
    {
        if ($this->filesystem()->writeStream($path, $stream) === false) {
            throw new RuntimeException("Vocabulary file [{$path}] can't be written.");
        }
    }

    public function deleteDirectory(string $prefix): void
    {
        $this->filesystem()->deleteDirectory($prefix);
    }

    private function filesystem(): Filesystem
    {
        return Storage::disk($this->diskName());
    }

    private function gcsObject(string $path): StorageObject
    {
        $filesystem = $this->filesystem();
        if (! $filesystem instanceof GoogleCloudStorageAdapter) {
            throw new RuntimeException("Disk [{$this->diskName()}] isn't Google Cloud Storage.");
        }

        $config = $filesystem->getConfig();
        $objectName = ltrim(trim($config['path_prefix'] ?? '', '/').'/'.$path, '/');

        return $filesystem->getClient()->bucket($config['bucket'])->object($objectName);
    }
}
