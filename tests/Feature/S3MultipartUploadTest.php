<?php

namespace Tests\Feature;

use App\Models\BackupStorage;
use App\Services\Backup\StorageFilesystems;
use App\Services\Storage\BackupS3Client;
use Aws\CommandInterface;
use Aws\Exception\MultipartUploadException;
use Aws\MockHandler;
use Aws\Result;
use Aws\S3\Exception\S3Exception;
use Aws\S3\S3Client;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use League\Flysystem\UnableToWriteFile;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class S3MultipartUploadTest extends TestCase
{
    use RefreshDatabase;

    public function test_cleanup_filters_by_age_and_prefix_and_paginates_after_a_storage_failure(): void
    {
        $this->freezeTime();
        Log::spy();
        BackupStorage::create(['name' => 'Недоступное хранилище', 'type' => BackupStorage::S3, 'settings' => [
            'bucket' => 'unavailable',
        ]]);
        $storage = BackupStorage::create(['name' => 'Хранилище бекапов', 'type' => BackupStorage::S3, 'settings' => [
            'bucket' => 'backup-bucket', 'prefix' => '/sk/',
        ]]);

        $handler = new MockHandler([
            function (CommandInterface $command): S3Exception {
                $this->assertSame('unavailable', $command['Bucket']);

                return new S3Exception('S3 is unavailable', $command);
            },
            function (CommandInterface $command): Result {
                $this->assertSame('ListMultipartUploads', $command->getName());
                $this->assertSame('backup-bucket', $command['Bucket']);
                $this->assertSame('sk/', $command['Prefix']);
                $this->assertNull($command['KeyMarker']);
                $this->assertNull($command['UploadIdMarker']);

                return new Result([
                    'Uploads' => [
                        $this->upload('sk/old', 'old', 25),
                        $this->upload('sk/fresh', 'fresh', 23),
                        $this->upload('sk/boundary', 'boundary', 24),
                        $this->upload('sk-other/old', 'outside', 25),
                    ],
                    'IsTruncated' => true,
                    'NextKeyMarker' => 'sk/marker',
                    'NextUploadIdMarker' => 'marker-id',
                ]);
            },
            $this->expectAbort('sk/old', 'old'),
            function (CommandInterface $command): Result {
                $this->assertSame('ListMultipartUploads', $command->getName());
                $this->assertSame('sk/', $command['Prefix']);
                $this->assertSame('sk/marker', $command['KeyMarker']);
                $this->assertSame('marker-id', $command['UploadIdMarker']);

                return new Result(['Uploads' => [$this->upload('sk/marker', 'older', 48)], 'IsTruncated' => false]);
            },
            $this->expectAbort('sk/marker', 'older'),
        ]);
        $this->app->instance(StorageFilesystems::class, $this->filesystems($handler));

        $this->artisan('storage:abort-stale-uploads')
            ->expectsOutput('Прервано multipart-загрузок S3: 2')
            ->assertFailed();

        $this->assertCount(0, $handler);
        Log::shouldHaveReceived('info')->with('Прервана просроченная multipart-загрузка S3', [
            'storage_id' => $storage->id, 'key' => 'sk/old', 'upload_id' => 'old',
        ])->once();
    }

    public function test_cleanup_uses_configured_age_for_bucket_without_prefix(): void
    {
        $this->freezeTime();
        config(['backup.s3_multipart_max_age_hours' => 6]);
        BackupStorage::create(['name' => 'Хранилище бекапов', 'type' => BackupStorage::S3, 'settings' => [
            'bucket' => 'backup-bucket',
        ]]);

        $handler = new MockHandler([
            function (CommandInterface $command): Result {
                $this->assertSame('ListMultipartUploads', $command->getName());
                $this->assertSame('', $command['Prefix']);

                return new Result(['Uploads' => [
                    $this->upload('servers/old', 'old', 7),
                    $this->upload('databases/fresh', 'fresh', 5),
                ]]);
            },
            $this->expectAbort('servers/old', 'old'),
        ]);
        $this->app->instance(StorageFilesystems::class, $this->filesystems($handler));

        $this->artisan('storage:abort-stale-uploads')
            ->expectsOutput('Прервано multipart-загрузок S3: 1')
            ->assertSuccessful();

        $this->assertCount(0, $handler);
    }

    #[DataProvider('abortOutcomes')]
    public function test_failed_multipart_write_aborts_the_upload_and_preserves_the_write_error(bool $abortFails): void
    {
        Log::spy();
        $handler = new MockHandler([
            new Result(['UploadId' => 'incomplete']),
            function (CommandInterface $command): S3Exception {
                $this->assertSame('UploadPart', $command->getName());

                return new S3Exception('Upload failed', $command);
            },
            $this->expectAbort('sk/files.tar.gz', 'incomplete', $abortFails),
        ]);

        $storage = new BackupStorage(['type' => BackupStorage::S3, 'settings' => [
            'bucket' => 'backup-bucket', 'prefix' => '/sk/',
        ]]);
        $disk = $this->filesystems($handler)->for($storage);
        $stream = fopen('php://temp', 'w+b');
        ftruncate($stream, 17 * 1024 * 1024);
        rewind($stream);

        try {
            $disk->writeStream('files.tar.gz', $stream, ['concurrency' => 1, 'part_size' => 20 * 1024 * 1024]);
            $this->fail('Ожидалась ошибка записи в S3');
        } catch (UnableToWriteFile $exception) {
            $this->assertInstanceOf(MultipartUploadException::class, $exception->getPrevious());
            $this->assertStringContainsString('Upload failed', $exception->getMessage());
        } finally {
            fclose($stream);
        }

        $this->assertCount(0, $handler);
        $context = ['key' => 'sk/files.tar.gz', 'upload_id' => 'incomplete'];
        if ($abortFails) {
            Log::shouldHaveReceived('warning')->with('Не удалось прервать multipart-загрузку S3 после ошибки записи', [
                ...$context,
                'exception_type' => S3Exception::class,
            ])->once();
        } else {
            Log::shouldHaveReceived('info')->with('Прервана multipart-загрузка S3 после ошибки записи', $context)->once();
        }
    }

    public static function abortOutcomes(): array
    {
        return [
            'abort succeeds' => [false],
            'abort fails' => [true],
        ];
    }

    private function upload(string $key, string $id, int $hoursAgo): array
    {
        return ['Key' => $key, 'UploadId' => $id, 'Initiated' => now()->subHours($hoursAgo)->toImmutable()];
    }

    private function expectAbort(string $key, string $id, bool $fails = false): callable
    {
        return function (CommandInterface $command) use ($key, $id, $fails): Result|S3Exception {
            $this->assertSame('AbortMultipartUpload', $command->getName());
            $this->assertSame('backup-bucket', $command['Bucket']);
            $this->assertSame($key, $command['Key']);
            $this->assertSame($id, $command['UploadId']);

            if ($fails) {
                return new S3Exception('Abort failed', $command);
            }

            return new Result;
        };
    }

    private function filesystems(MockHandler $handler): StorageFilesystems
    {
        return new class($handler) extends StorageFilesystems
        {
            public function __construct(private MockHandler $handler) {}

            protected function s3Client(array $settings): S3Client
            {
                return new BackupS3Client([
                    'region' => 'us-east-1',
                    'credentials' => ['key' => 'test-key', 'secret' => 'test-secret'],
                    'handler' => $this->handler,
                    'retries' => 0,
                ]);
            }
        };
    }
}
