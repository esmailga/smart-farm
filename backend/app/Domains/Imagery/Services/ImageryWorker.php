<?php

namespace App\Domains\Imagery\Services;

use Illuminate\Support\Facades\Http;

/** HTTP client for the Python imagery worker (imagery-worker/). */
class ImageryWorker
{
    /**
     * @param  array<string, mixed>  $request  see imagery-worker/worker/app.py
     * @return array{scenes: list<array<string, mixed>>, more: bool}
     */
    public function process(array $request): array
    {
        return Http::baseUrl((string) config('imagery.worker_url'))
            ->timeout((int) config('imagery.timeout'))
            ->acceptJson()
            ->post('/process', $request)
            ->throw()
            ->json();
    }
}
