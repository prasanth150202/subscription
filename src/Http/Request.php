<?php

declare(strict_types=1);

namespace App\Http;

use App\Config;

final class Request
{
    private ?array $parsedBody = null;
    private ?string $raw = null;

    /** @param array<string, string> $headers lower-case names */
    public function __construct(
        public readonly string $method,
        public readonly string $path,
        public readonly array $headers,
        private readonly string $ip,
        private readonly int $bodyLimit
    ) {
    }

    public static function fromGlobals(): self
    {
        $headers = [];
        foreach ($_SERVER as $key => $value) {
            if (str_starts_with($key, 'HTTP_')) {
                $headers[strtolower(str_replace('_', '-', substr($key, 5)))] = (string) $value;
            }
        }
        foreach (['CONTENT_TYPE' => 'content-type', 'CONTENT_LENGTH' => 'content-length'] as $key => $name) {
            if (isset($_SERVER[$key]) && $_SERVER[$key] !== '') {
                $headers[$name] = (string) $_SERVER[$key];
            }
        }
        // Apache with PHP-FPM/CGI can hide the Authorization header.
        if (!isset($headers['authorization'])) {
            if (!empty($_SERVER['REDIRECT_HTTP_AUTHORIZATION'])) {
                $headers['authorization'] = (string) $_SERVER['REDIRECT_HTTP_AUTHORIZATION'];
            } elseif (isset($_SERVER['PHP_AUTH_USER'])) {
                $headers['authorization'] = 'Basic ' . base64_encode($_SERVER['PHP_AUTH_USER'] . ':' . ($_SERVER['PHP_AUTH_PW'] ?? ''));
            }
        }

        $method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
        $path = rawurldecode((string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH));
        // Like Express without strict routing: /admin/ matches /admin.
        $path = $path === '/' ? '/' : (rtrim($path, '/') ?: '/');

        // Behind a reverse proxy in production: trust the last X-Forwarded-For hop (Express "trust proxy" 1).
        $ip = (string) ($_SERVER['REMOTE_ADDR'] ?? '');
        if (Config::isProduction() && !empty($headers['x-forwarded-for'])) {
            $hops = array_map('trim', explode(',', $headers['x-forwarded-for']));
            $ip = end($hops) ?: $ip;
        }

        $bodyLimit = str_starts_with($path, '/webhooks/') ? 1024 * 1024 : 100 * 1024;
        return new self($method, $path, $headers, $ip, $bodyLimit);
    }

    public function header(string $name): ?string
    {
        return $this->headers[strtolower($name)] ?? null;
    }

    public function ip(): string
    {
        return $this->ip;
    }

    public function isContentType(string $type): bool
    {
        return str_starts_with(strtolower(trim($this->header('content-type') ?? '')), $type);
    }

    /** The exact request bytes. Throws a 413 HttpError past the size limit. */
    public function rawBody(): string
    {
        if ($this->raw === null) {
            if ((int) ($this->header('content-length') ?? 0) > $this->bodyLimit) {
                throw new HttpError(413, 'Payload too large');
            }
            $raw = (string) file_get_contents('php://input', false, null, 0, $this->bodyLimit + 1);
            if (strlen($raw) > $this->bodyLimit) {
                throw new HttpError(413, 'Payload too large');
            }
            $this->raw = $raw;
        }
        return $this->raw;
    }

    /** JSON or form-encoded body as an array; anything else gives null. */
    public function body(): ?array
    {
        if ($this->parsedBody === null) {
            if ($this->isContentType('application/json')) {
                $raw = $this->rawBody();
                $data = json_decode($raw, true);
                if (json_last_error() !== JSON_ERROR_NONE) {
                    throw new HttpError(400, 'Request body is not valid JSON');
                }
                $this->parsedBody = ['value' => is_array($data) ? $data : null];
            } elseif ($this->isContentType('application/x-www-form-urlencoded')) {
                parse_str($this->rawBody(), $data);
                $this->parsedBody = ['value' => $data];
            } elseif ($this->isContentType('multipart/form-data')) {
                // PHP has already parsed it (php://input is empty for multipart). Razorpay Checkout's
                // redirect can post this way.
                $this->parsedBody = ['value' => $_POST];
            } else {
                $this->parsedBody = ['value' => null];
            }
        }
        return $this->parsedBody['value'];
    }
}
