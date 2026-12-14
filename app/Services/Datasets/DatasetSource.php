<?php

namespace App\Services\Datasets;

/**
 * The S3-compatible store datasets are fetched from, read from
 * `yak.datasets.s3`. Only the one-shot data sandbox ever receives the
 * credential file; everything else uses the non-secret accessors.
 */
final class DatasetSource
{
    private function __construct(
        private readonly string $endpoint,
        private readonly string $region,
        private readonly string $bucket,
        #[\SensitiveParameter] private readonly string $accessKey,
        #[\SensitiveParameter] private readonly string $secret,
        private readonly bool $usesPathStyle,
    ) {}

    public static function fromConfig(): self
    {
        return new self(
            endpoint: (string) config('yak.datasets.s3.endpoint'),
            region: (string) config('yak.datasets.s3.region'),
            bucket: (string) config('yak.datasets.s3.bucket'),
            accessKey: (string) config('yak.datasets.s3.access_key'),
            secret: (string) config('yak.datasets.s3.secret'),
            usesPathStyle: (bool) config('yak.datasets.s3.use_path_style_endpoint'),
        );
    }

    public function isConfigured(): bool
    {
        return $this->endpoint !== '' && $this->bucket !== '' && $this->accessKey !== '' && $this->secret !== '';
    }

    /**
     * The settings an operator still has to fill in, by environment variable.
     *
     * @return list<string>
     */
    public function missingSettings(): array
    {
        return array_keys(array_filter([
            'YAK_DATASETS_S3_ENDPOINT' => $this->endpoint,
            'YAK_DATASETS_S3_BUCKET' => $this->bucket,
            'YAK_DATASETS_S3_ACCESS_KEY' => $this->accessKey,
            'YAK_DATASETS_S3_SECRET' => $this->secret,
        ], fn (#[\SensitiveParameter] string $value): bool => $value === ''));
    }

    /**
     * The credentials the aws cli reads from the environment.
     *
     * @return array<string, string>
     */
    public function awsEnvironment(): array
    {
        return ['AWS_ACCESS_KEY_ID' => $this->accessKey, 'AWS_SECRET_ACCESS_KEY' => $this->secret];
    }

    public function endpoint(): string
    {
        return $this->endpoint;
    }

    public function region(): string
    {
        return $this->region;
    }

    public function bucket(): string
    {
        return $this->bucket;
    }

    public function usesPathStyle(): bool
    {
        return $this->usesPathStyle;
    }

    /**
     * The aws credentials ini for the data sandbox; built only here.
     */
    public function credentialFile(): string
    {
        return "[default]\naws_access_key_id = {$this->accessKey}\naws_secret_access_key = {$this->secret}\n";
    }

    /**
     * Every value that must be scrubbed from command output and logs.
     *
     * @return list<string>
     */
    public function secrets(): array
    {
        return [$this->accessKey, $this->secret];
    }
}
