<?php

namespace Paymenter\Extensions\Servers\Datalix;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

/** The way to Datalix. A no is Refused: nothing happened there. Everything else that is not a yes is Unsure: it may have happened. */
final class Api
{
    public const string BASE = 'https://backend.datalix.de/v1';

    public function __construct(#[\SensitiveParameter] private readonly string $key) {}

    public static function id(mixed $id): bool
    {
        return is_string($id) && preg_match('/^[0-9a-f-]{8,64}$/i', $id) === 1;
    }

    public function get(string $path): array
    {
        return $this->ask('get', $path);
    }

    public function post(string $path, array $data = []): array
    {
        return $this->ask('post', $path, $data);
    }

    public function delete(string $path): array
    {
        return $this->ask('delete', $path);
    }

    private function ask(string $method, string $path, array $data = []): array
    {
        $http = Http::withToken($this->key)->acceptJson()->withoutRedirecting()->connectTimeout(8)->timeout(25);
        if ($data) {
            $http = $http->asMultipart();
            $data = array_map(fn ($key, $value) => ['name' => $key, 'contents' => (string) $value], array_keys($data), $data);
        }
        try {
            $answer = $http->$method(config('datalix.base', self::BASE).'/'.$path, $data);
        } catch (ConnectionException) {
            throw new Unsure('Datalix did not answer.');
        }
        $code = $answer->json('error_code');
        $trace = substr((string) $answer->header('X-Request-Id'), 0, 80);
        if ($answer->successful()) {
            return is_array($answer->json()) ? $answer->json() : [];
        }
        // This one failure of theirs says itself that nothing was paid.
        if ($answer->clientError() || $code === 'gameservercreatefailed') {
            throw new Refused(is_string($code) ? substr($code, 0, 60) : 'http'.$answer->status(), $answer->status(), $trace);
        }
        throw new Unsure('Datalix answered with '.$answer->status().($trace ? " ($trace)" : '').'.');
    }
}
