<?php

declare(strict_types=1);

namespace App\Services\AI;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Arr;
use RuntimeException;

class DeepSeekClient implements TranslationProvider
{
    /** Set for 30 minutes after DeepSeek answers 402, so callers stop sending requests that cannot succeed. */
    public const OUT_OF_CREDIT_KEY = 'deepseek:out_of_credit';

    private string $baseUrl;
    private string $model;
    private string $apiKey;
    private int $connectTimeout;
    private int $timeout;
    private int $retryTimes;
    private int $retryDelayMs;
    private int $rateLimit = 60;
    private int $ratePeriod = 60;

    public function __construct()
    {
        $config = config('services.deepseek', []);
        $this->baseUrl = rtrim((string) ($config['base_url'] ?? 'https://api.deepseek.com'), '/');
        $this->model = (string) ($config['model'] ?? 'deepseek-chat');
        $this->apiKey = (string) ($config['key'] ?? '');
        $this->connectTimeout = (int) ($config['connect_timeout'] ?? 10);
        $this->timeout = (int) ($config['timeout'] ?? 45);
        $this->retryTimes = max(0, (int) ($config['retry_times'] ?? 3));
        $this->retryDelayMs = max(0, (int) ($config['retry_delay_ms'] ?? 500));
        // optional rate limit settings
        $this->rateLimit = (int) ($config['rate_limit'] ?? $this->rateLimit);
        $this->ratePeriod = (int) ($config['rate_limit_period'] ?? $this->ratePeriod);
    }

    public function translate(string $text, string $source, string $target): string
    {
        if ($this->apiKey === '') {
            throw new RuntimeException('DeepSeek API key is not configured.');
        }

        if ($text === '') {
            return '';
        }

        $targetName = $this->localeToLanguage($target);

        $result = $this->chat([
            [
                'role' => 'system',
                'content' => 'You are a translator. Output ONLY the translation in ' . $targetName . '. No explanations or anything else.',
            ],
            [
                'role' => 'user',
                'content' => "Translate to {$targetName}: {$text}",
            ],
        ], 0.1);

        logger()->info('Translation result', [
            'source' => $source,
            'target' => $target,
            'input' => substr($text, 0, 100),
            'output' => substr($result, 0, 100),
        ]);

        return $result;
    }

    /**
     * @param array<int, array{role: string, content: string}> $messages
     */
    public function chat(array $messages, float $temperature = 0.4, ?int $customTimeout = null): string
    {
        if ($this->apiKey === '') {
            throw new RuntimeException('DeepSeek API key is not configured.');
        }

        if (Cache::has(self::OUT_OF_CREDIT_KEY)) {
            throw new TranslationOutOfCreditException('DeepSeek is out of credit; translations are paused. Top up the DeepSeek account.');
        }

        // Simple rate limiting using Laravel RateLimiter
        $key = 'deepseek:chat';
        if (class_exists(\Illuminate\Support\Facades\RateLimiter::class)) {
            if (\Illuminate\Support\Facades\RateLimiter::tooManyAttempts($key, $this->rateLimit)) {
                throw new RuntimeException('DeepSeek rate limit exceeded.');
            }
        }

        $timeout = $customTimeout ?? $this->timeout;

        try {
            $response = Http::withToken($this->apiKey)
                ->connectTimeout($this->connectTimeout)
                ->timeout($timeout)
                ->retry($this->retryTimes, $this->retryDelayMs, function ($exception): bool {
                    if ($exception instanceof ConnectionException) {
                        return true;
                    }

                    if ($exception instanceof RequestException) {
                        $status = $exception->response?->status();
                        return in_array($status, [408, 425, 429, 500, 502, 503, 504], true);
                    }

                    return false;
                })
                ->post("{$this->baseUrl}/v1/chat/completions", [
                    'model' => $this->model,
                    'temperature' => $temperature,
                    'messages' => $messages,
                ]);
        } catch (ConnectionException $exception) {
            throw new RuntimeException('DeepSeek request failed: ' . $exception->getMessage(), 0, $exception);
        } catch (RequestException $exception) {
            // retry() rethrows the raw exception; keep that for every status except an empty balance.
            if ($exception->response?->status() === 402) {
                throw $this->outOfCredit($exception);
            }
            throw $exception;
        }

        try {
            $response->throw();
        } catch (RequestException $exception) {
            if ($exception->response?->status() === 402) {
                throw $this->outOfCredit($exception);
            }
            throw new RuntimeException($this->formatRequestException($exception), 0, $exception);
        }

        // Mark attempt after successful response
        if (class_exists(\Illuminate\Support\Facades\RateLimiter::class)) {
            \Illuminate\Support\Facades\RateLimiter::hit($key, $this->ratePeriod);
        }

        $data = $response->json();
        $content = $data['choices'][0]['message']['content'] ?? null;

        if (! is_string($content)) {
            throw new RuntimeException('DeepSeek response missing content.');
        }

        return trim($content);
    }

    private function outOfCredit(RequestException $exception): TranslationOutOfCreditException
    {
        if (Cache::add(self::OUT_OF_CREDIT_KEY, true, now()->addMinutes(30))) {
            Log::warning('DeepSeek is out of credit; pausing translations for 30 minutes.');
        }

        return new TranslationOutOfCreditException($this->formatRequestException($exception), 402, $exception);
    }

    private function formatRequestException(RequestException $exception): string
    {
        $response = $exception->response;
        $status = $response?->status();
        $payload = $response?->json();

        $message = is_array($payload)
            ? Arr::get($payload, 'error.message')
            : null;
        $code = is_array($payload)
            ? Arr::get($payload, 'error.code')
            : null;

        if ($status === 402 || strcasecmp((string) $message, 'Insufficient Balance') === 0) {
            return 'DeepSeek translation failed: insufficient account balance. Top up the DeepSeek account or switch the translation provider.';
        }

        if ($status === 429) {
            return 'DeepSeek translation failed: rate limit exceeded. Please try again shortly.';
        }

        if (is_string($message) && trim($message) !== '') {
            $suffix = is_string($code) && trim($code) !== '' ? " ({$code})" : '';

            return 'DeepSeek request failed: ' . trim($message) . $suffix;
        }

        return 'DeepSeek request failed: ' . $exception->getMessage();
    }

    public function localeToLanguage(string $locale): string
    {
        $map = [
            'en' => 'English',
            'fr' => 'French',
            'es' => 'Spanish',
            'de' => 'German',
            'it' => 'Italian',
            'pt' => 'Portuguese',
            'nl' => 'Dutch',
            'pl' => 'Polish',
            'sv' => 'Swedish',
            'fi' => 'Finnish',
            'no' => 'Norwegian',
            'da' => 'Danish',
            'ru' => 'Russian',
            'zh' => 'Chinese',
            'zh-cn' => 'Chinese (Simplified)',
            'zh-tw' => 'Chinese (Traditional)',
            'ja' => 'Japanese',
            'ko' => 'Korean',
            'ar' => 'Arabic',
        ];

        $key = strtolower(trim($locale));
        return $map[$key] ?? $locale;
    }
}
