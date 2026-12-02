<?php

namespace App\Services\Storage;

use Aws\Exception\MultipartUploadException;
use Aws\S3\Exception\S3Exception;
use Aws\S3\S3Client;
use Illuminate\Support\Facades\Log;
use Throwable;

class BackupS3Client extends S3Client
{
    public function __construct(array $config)
    {
        parent::__construct(['service' => 's3', 'exception_class' => S3Exception::class] + $config);
    }

    public function upload($bucket, $key, $body, $acl = 'private', array $options = [])
    {
        try {
            return parent::upload($bucket, $key, $body, $acl, $options);
        } catch (MultipartUploadException $failure) {
            $upload = $failure->getState()->getId();

            if (! empty($upload['UploadId'])) {
                $context = ['key' => $upload['Key'], 'upload_id' => $upload['UploadId']];

                try {
                    $this->abortMultipartUpload($upload);
                    Log::info('Прервана multipart-загрузка S3 после ошибки записи', $context);
                } catch (Throwable $abortFailure) {
                    Log::warning('Не удалось прервать multipart-загрузку S3 после ошибки записи', [
                        ...$context,
                        'exception_type' => $abortFailure::class,
                    ]);
                }
            }

            throw $failure;
        }
    }
}
