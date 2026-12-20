<?php

declare(strict_types=1);

namespace Escalated\Symfony\Mail\Inbound;

use Psr\Log\LoggerInterface;

final class SesStorage
{
    private const MAX_BYTES = 40 * 1024 * 1024;

    private const EMPTY_PAYLOAD_HASH = 'e3b0c44298fc1c149afbf4c8996fb92427ae41e4649b934ca495991b7852b855';

    public function __construct(
        private string $region,
        private string $accessKey,
        private string $secretKey,
        private ?string $sessionToken = null,
    ) {
    }

    /** Only call after authentication of the inbound notification. */
    public static function read(array $action, ?\Closure $open = null, ?LoggerInterface $logger = null): ?string
    {
        if ('S3' !== ($action['type'] ?? null)) {
            return null;
        }
        $bucket = self::env('ESCALATED_SES_S3_BUCKET');
        $notifiedBucket = is_string($action['bucketName'] ?? null) ? $action['bucketName'] : '';
        if (null === $bucket) {
            $logger?->warning('[SESInboundParser] SES stored this message in S3, but ESCALATED_SES_S3_BUCKET is not set; it is processed without its body or attachments.', ['bucket' => $notifiedBucket]);

            return null;
        }
        if ($notifiedBucket !== $bucket) {
            $logger?->warning('[SESInboundParser] SES notification names a bucket other than ESCALATED_SES_S3_BUCKET; the message was not read.', ['bucket' => $notifiedBucket]);

            return null;
        }

        $key = $action['objectKey'] ?? null;
        $region = self::env('ESCALATED_SES_S3_REGION') ?? self::env('ESCALATED_SES_REGION') ?? 'us-east-1';
        $id = self::env('ESCALATED_SES_S3_KEY') ?? self::env('AWS_ACCESS_KEY_ID');
        $secret = self::env('ESCALATED_SES_S3_SECRET') ?? self::env('AWS_SECRET_ACCESS_KEY');
        $token = self::env('ESCALATED_SES_S3_SESSION_TOKEN') ?? self::env('AWS_SESSION_TOKEN');
        if (!$id || !$secret || !is_string($key) || '' === $key
            || !preg_match('/^[a-z0-9-]+$/D', $region) || !preg_match('/^[a-z0-9][a-z0-9.-]*[a-z0-9]$/D', $bucket)
            || preg_match('~(?:^|/)\.{1,2}(?:/|$)~', $key) || preg_match('/[\r\n]/', $id.($token ?? ''))) {
            throw new SesStorageException('Invalid SES S3 configuration or object key.');
        }

        $reader = new self($region, $id, $secret, $token);
        [$host, $path] = $reader->location($bucket, $key);
        $headers = $reader->signedHeaders('GET', $host, $path, new \DateTimeImmutable());
        unset($headers['host']);
        $headers['accept-encoding'] = 'identity';

        return self::download('https://'.$host.$path, $headers, $open);
    }

    /**
     * A setting from $_ENV (where Symfony's Dotenv puts .env values) or the
     * process environment. Empty values count as unset.
     */
    private static function env(string $name): ?string
    {
        $value = $_ENV[$name] ?? getenv($name);

        return is_string($value) && '' !== $value ? $value : null;
    }

    /** @param array<string, string> $headers */
    private static function download(string $url, array $headers, ?\Closure $open): string
    {
        $lines = [];
        foreach ($headers as $name => $value) {
            $lines[] = $name.': '.$value;
        }
        $context = stream_context_create(['http' => [
            'header' => $lines,
            'follow_location' => 0,
            'timeout' => 30,
            'ignore_errors' => true,
        ]]);
        if (null !== $open) {
            [$stream, $responseHeaders] = $open($url, $context);
        } else {
            $stream = @fopen($url, 'rb', false, $context);
        }
        if (!is_resource($stream)) {
            throw new SesStorageException('Failed to read SES S3 message.');
        }
        try {
            $response = $responseHeaders ?? stream_get_meta_data($stream)['wrapper_data'] ?? [];
            if (!preg_match('~^HTTP/\S+\s+200(?:\s|$)~', $response[0] ?? '')) {
                throw new SesStorageException('Unexpected SES S3 response.');
            }
            $size = null;
            foreach ($response as $line) {
                if (preg_match('/^Content-Length:\s*(\d+)$/i', $line, $match)) {
                    $size = (int) $match[1];
                }
            }
            if ($size > self::MAX_BYTES) {
                throw new SesStorageException('Oversized SES S3 message.');
            }
            $raw = stream_get_contents($stream, self::MAX_BYTES + 1);
            if (false === $raw || '' === $raw || strlen($raw) > self::MAX_BYTES || !feof($stream)
                || (null !== $size && $size !== strlen($raw))) {
                throw new SesStorageException('Invalid SES S3 message size.');
            }

            return $raw;
        } finally {
            fclose($stream);
        }
    }

    /**
     * Host and canonical path for an object. Virtual-hosted style, except
     * for bucket names with dots, which the S3 TLS certificate does not
     * cover and which therefore use path style.
     *
     * @return array{0: string, 1: string}
     */
    private function location(string $bucket, string $key): array
    {
        $encodedKey = implode('/', array_map('rawurlencode', explode('/', $key)));

        return str_contains($bucket, '.')
            ? ["s3.{$this->region}.amazonaws.com", '/'.rawurlencode($bucket).'/'.$encodedKey]
            : ["{$bucket}.s3.{$this->region}.amazonaws.com", '/'.$encodedKey];
    }

    /**
     * The request headers, including Authorization, for an unsigned-body
     * request (GET) under AWS Signature Version 4.
     *
     * @param array<string, string> $extraHeaders Further headers to sign, e.g. Range.
     *
     * @return array<string, string> lower-cased header names
     */
    private function signedHeaders(string $method, string $host, string $path, \DateTimeInterface $now, array $extraHeaders = []): array
    {
        $amzDate = gmdate('Ymd\THis\Z', $now->getTimestamp());
        $date = substr($amzDate, 0, 8);

        $headers = array_change_key_case($extraHeaders, CASE_LOWER) + [
            'host' => $host,
            'x-amz-content-sha256' => self::EMPTY_PAYLOAD_HASH,
            'x-amz-date' => $amzDate,
        ];
        if (null !== $this->sessionToken) {
            $headers['x-amz-security-token'] = $this->sessionToken;
        }
        ksort($headers);

        $canonicalHeaders = '';
        foreach ($headers as $name => $value) {
            $canonicalHeaders .= $name.':'.trim((string) preg_replace('/\s+/', ' ', $value))."\n";
        }
        $signedHeaderNames = implode(';', array_keys($headers));

        $canonicalRequest = implode("\n", [
            $method, $path, '', $canonicalHeaders, $signedHeaderNames, self::EMPTY_PAYLOAD_HASH,
        ]);

        $scope = "{$date}/{$this->region}/s3/aws4_request";
        $stringToSign = implode("\n", ['AWS4-HMAC-SHA256', $amzDate, $scope, hash('sha256', $canonicalRequest)]);

        $signingKey = hash_hmac('sha256', 'aws4_request',
            hash_hmac('sha256', 's3',
                hash_hmac('sha256', $this->region,
                    hash_hmac('sha256', $date, 'AWS4'.$this->secretKey, true), true), true), true);

        $headers['authorization'] = sprintf(
            'AWS4-HMAC-SHA256 Credential=%s/%s,SignedHeaders=%s,Signature=%s',
            $this->accessKey, $scope, $signedHeaderNames, hash_hmac('sha256', $stringToSign, $signingKey),
        );

        return $headers;
    }
}
