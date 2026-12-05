<?php
/**
 * AWS Signature Version 4 for the Amazon SES API.
 *
 * @package MazeSmtp
 * @since   1.4.0
 */

declare(strict_types=1);

namespace MazeSmtp\Mail\Api;

defined('ABSPATH') || exit;

/**
 * Signs one HTTPS request with AWS Signature Version 4. The algorithm is small, so it is written here instead of adding
 * an SDK: the unit tests check it against the signatures the AWS SDK for Python produces for the same inputs.
 *
 * The caller sends the headers it signed, plus the `Host` header that WordPress adds from the URL. The signature covers
 * `host` and `x-amz-date` in every request.
 *
 * @since 1.4.0
 */
final class AwsSigV4
{
    public const ALGORITHM = 'AWS4-HMAC-SHA256';

    /**
     * The `Authorization` and `X-Amz-Date` headers for one request.
     *
     * @since 1.4.0
     * @param array<string, string> $headers Headers to sign besides `host` and `x-amz-date`, for example `Content-Type`.
     * @return array{Authorization: string, X-Amz-Date: string}
     * @throws \InvalidArgumentException When the URL is not absolute.
     */
    public static function sign(
        string $method,
        string $url,
        array $headers,
        string $body,
        string $region,
        string $service,
        string $accessKeyId,
        string $secretAccessKey,
        \DateTimeImmutable $now,
    ): array {
        $parts = wp_parse_url($url);
        if (!is_array($parts) || !isset($parts['host'])) {
            throw new \InvalidArgumentException('A signed request needs an absolute URL.');
        }

        $amzDate = $now->setTimezone(new \DateTimeZone('UTC'))->format('Ymd\THis\Z');
        $date    = substr($amzDate, 0, 8);

        $all = [
            'host'       => strtolower($parts['host']) . (isset($parts['port']) ? ':' . $parts['port'] : ''),
            'x-amz-date' => $amzDate,
        ];
        foreach ($headers as $name => $value) {
            $all[strtolower($name)] = (string) preg_replace('/\s+/', ' ', trim($value));
        }
        ksort($all);

        $signedHeaders    = implode(';', array_keys($all));
        $canonicalHeaders = '';
        foreach ($all as $name => $value) {
            $canonicalHeaders .= $name . ':' . $value . "\n";
        }

        $canonicalRequest = implode("\n", [
            strtoupper($method),
            self::canonicalPath($parts['path'] ?? '/'),
            self::canonicalQuery($parts['query'] ?? ''),
            $canonicalHeaders,
            $signedHeaders,
            hash('sha256', $body),
        ]);

        $scope        = implode('/', [$date, $region, $service, 'aws4_request']);
        $stringToSign = implode("\n", [self::ALGORITHM, $amzDate, $scope, hash('sha256', $canonicalRequest)]);

        $dateKey    = hash_hmac('sha256', $date, 'AWS4' . $secretAccessKey, true);
        $regionKey  = hash_hmac('sha256', $region, $dateKey, true);
        $serviceKey = hash_hmac('sha256', $service, $regionKey, true);
        $signingKey = hash_hmac('sha256', 'aws4_request', $serviceKey, true);
        $signature  = hash_hmac('sha256', $stringToSign, $signingKey);

        return [
            'Authorization' => sprintf(
                '%s Credential=%s/%s, SignedHeaders=%s, Signature=%s',
                self::ALGORITHM,
                $accessKeyId,
                $scope,
                $signedHeaders,
                $signature,
            ),
            'X-Amz-Date'    => $amzDate,
        ];
    }

    /**
     * Each path segment encoded once, with the slashes kept.
     *
     * @since 1.4.0
     */
    protected static function canonicalPath(string $path): string
    {
        return implode('/', array_map(
            static fn (string $segment): string => rawurlencode(rawurldecode($segment)),
            explode('/', $path),
        ));
    }

    /**
     * The query string sorted by name, then value, with every name and value encoded once.
     *
     * @since 1.4.0
     */
    protected static function canonicalQuery(string $query): string
    {
        if ($query === '') {
            return '';
        }

        $pairs = [];
        foreach (explode('&', $query) as $pair) {
            [$name, $value] = array_pad(explode('=', $pair, 2), 2, '');
            $pairs[]        = [rawurlencode(rawurldecode($name)), rawurlencode(rawurldecode($value))];
        }

        usort($pairs, static fn (array $a, array $b): int => [$a[0], $a[1]] <=> [$b[0], $b[1]]);

        return implode('&', array_map(static fn (array $pair): string => $pair[0] . '=' . $pair[1], $pairs));
    }
}
