<?php

namespace App\Services\Backup;

use App\Models\BackupStorage;
use App\Services\Storage\BackupS3Client;
use App\Services\Storage\YandexDiskAdapter;
use App\Services\Storage\YandexDiskClient;
use Aws\S3\S3Client;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Filesystem\AwsS3V3Adapter;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Support\Facades\Storage;
use League\Flysystem\AwsS3V3\AwsS3V3Adapter as S3Adapter;
use League\Flysystem\AwsS3V3\PortableVisibilityConverter;
use League\Flysystem\Filesystem as Flysystem;
use League\Flysystem\Visibility;

/**
 * Файловая система хранилища бекапов: локальный диск `backups`, бакет S3 или папка на Яндекс Диске.
 * Пути внутри — одинаковые (`servers/5/2026-10-14_120000-17/files.tar.gz`).
 */
class StorageFilesystems
{
    public function for(BackupStorage $storage): Filesystem
    {
        if ($storage->type === BackupStorage::LOCAL) {
            return Storage::disk('backups');
        }

        $s = $storage->settings ?? [];

        if ($storage->type === BackupStorage::YANDEX_DISK) {
            $adapter = new YandexDiskAdapter(new YandexDiskClient((string) ($s['token'] ?? '')), ($s['folder'] ?? '') ?: 'disk:/SystemKeeper');
            $config = ['throw' => true, 'report' => false];

            return new FilesystemAdapter(new Flysystem($adapter, $config), $adapter, $config);
        }

        return $this->s3($storage);
    }

    public function s3(BackupStorage $storage): AwsS3V3Adapter
    {
        $settings = $storage->settings ?? [];
        $config = [
            'bucket' => $settings['bucket'] ?? '',
            'root' => trim((string) ($settings['prefix'] ?? ''), '/'),
            'throw' => true,
            'report' => false,
        ];

        $client = $this->s3Client($settings);
        $adapter = new S3Adapter($client, $config['bucket'], $config['root'], new PortableVisibilityConverter(Visibility::PUBLIC), streamReads: false);

        $flysystem = new Flysystem($adapter, [
            'retain_visibility' => ! str_contains($settings['endpoint'] ?? '', 'r2.cloudflarestorage.com'),
        ]);

        return new AwsS3V3Adapter($flysystem, $adapter, $config, $client);
    }

    protected function s3Client(array $settings): S3Client
    {
        $config = [
            'version' => 'latest',
            'region' => ($settings['region'] ?? '') ?: 'us-east-1',
            'endpoint' => ($settings['endpoint'] ?? '') ?: null,
            'use_path_style_endpoint' => (bool) ($settings['path_style'] ?? false),
        ];
        if (! empty($settings['key']) && ! empty($settings['secret'])) {
            $config['credentials'] = ['key' => $settings['key'], 'secret' => $settings['secret']];
        }

        return new BackupS3Client($config);
    }
}
