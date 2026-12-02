<?php

namespace App\Console\Commands;

use App\Models\BackupStorage;
use App\Services\Backup\StorageFilesystems;
use Carbon\CarbonInterface;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

#[Signature('storage:abort-stale-uploads')]
#[Description('Прервать просроченные multipart-загрузки в хранилищах S3')]
class AbortStaleUploads extends Command
{
    public function handle(StorageFilesystems $filesystems): int
    {
        $before = now()->subHours(max(1, config('backup.s3_multipart_max_age_hours')));
        $failed = false;
        $aborted = 0;

        foreach (BackupStorage::query()->where('type', BackupStorage::S3)->lazyById() as $storage) {
            try {
                $this->abortForStorage($filesystems, $storage, $before, $aborted, $failed);
            } catch (Throwable $exception) {
                $failed = true;
                Log::warning('Не удалось проверить multipart-загрузки S3', [
                    'storage_id' => $storage->id,
                    'exception_type' => $exception::class,
                ]);
                $this->error("Не удалось проверить хранилище S3 #{$storage->id}.");
            }
        }

        $this->line("Прервано multipart-загрузок S3: {$aborted}");

        return $failed ? self::FAILURE : self::SUCCESS;
    }

    private function abortForStorage(StorageFilesystems $filesystems, BackupStorage $storage, CarbonInterface $before, int &$aborted, bool &$failed): void
    {
        $disk = $filesystems->s3($storage);
        $client = $disk->getClient();
        $config = $disk->getConfig();
        $prefix = $disk->path('');
        $params = ['Bucket' => $config['bucket'], 'Prefix' => $prefix];
        $markers = [];

        do {
            $page = $client->listMultipartUploads($params + $markers);

            foreach ($page['Uploads'] ?? [] as $upload) {
                if (! str_starts_with($upload['Key'], $prefix) || Carbon::parse($upload['Initiated'])->greaterThanOrEqualTo($before)) {
                    continue;
                }

                $context = ['storage_id' => $storage->id, 'key' => $upload['Key'], 'upload_id' => $upload['UploadId']];

                try {
                    $client->abortMultipartUpload([
                        'Bucket' => $params['Bucket'],
                        'Key' => $upload['Key'],
                        'UploadId' => $upload['UploadId'],
                    ]);
                    $aborted++;
                    Log::info('Прервана просроченная multipart-загрузка S3', $context);
                } catch (Throwable $exception) {
                    $failed = true;
                    Log::warning('Не удалось прервать просроченную multipart-загрузку S3', [
                        ...$context,
                        'exception_type' => $exception::class,
                    ]);
                }
            }

            if (! ($page['IsTruncated'] ?? false)) {
                break;
            }

            $next = ['KeyMarker' => $page['NextKeyMarker'], 'UploadIdMarker' => $page['NextUploadIdMarker']];
            if (! isset($next['KeyMarker'], $next['UploadIdMarker']) || $next === $markers) {
                throw new RuntimeException('S3 не вернул новые маркеры для следующей страницы.');
            }
            $markers = $next;
        } while (true);
    }
}
