<?php

namespace Tests\Feature;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class AiProviderProbeTest extends TestCase
{
    public function test_probe_treats_an_auth_challenge_as_connectivity_without_sending_a_key(): void
    {
        Http::preventStrayRequests();
        Http::fake([
            'https://api.openai.com/*' => Http::response([
                'error' => ['code' => 'invalid_api_key', 'message' => 'no key'],
            ], 401),
            'https://api.anthropic.com/*' => Http::response([
                'error' => ['type' => 'authentication_error', 'message' => 'no key'],
            ], 401),
        ]);

        $this->artisan('ai:probe')
            ->expectsOutputToContain('pide una clave API')
            ->assertSuccessful();

        Http::assertSent(function ($request) {
            if ($request->url() !== 'https://api.openai.com/v1/responses') {
                return false;
            }

            return ! $request->hasHeader('Authorization')
                && ($request->data()['model'] ?? null) === 'gpt-6.1-terra';
        });
        Http::assertSent(function ($request) {
            if ($request->url() !== 'https://api.anthropic.com/v1/messages') {
                return false;
            }

            return ! $request->hasHeader('x-api-key')
                && $request->hasHeader('anthropic-version')
                && ($request->data()['model'] ?? null) === 'claude-haiku-5-5';
        });
    }

    public function test_saved_key_is_accepted_only_when_the_model_endpoint_says_so(): void
    {
        Http::fake([
            'https://api.openai.com/v1/models/gpt-6-luna' => Http::response(['id' => 'gpt-6-luna'], 200),
            'https://api.anthropic.com/v1/models/claude-haiku-5-5' => Http::response([
                'error' => ['type' => 'authentication_error'],
            ], 401),
        ]);

        $probe = app(\App\Services\Ai\AiProviderProbe::class);

        $accepted = $probe->authenticate('openai', 'gpt-6-luna', 'sk-test');
        $this->assertTrue($accepted['established']);
        $this->assertSame('connected', $accepted['outcome']);

        $rejected = $probe->authenticate('anthropic', 'claude-haiku-5-5', 'sk-ant-test');
        $this->assertFalse($rejected['established']);
        $this->assertSame('rejected_key', $rejected['outcome']);
    }

    public function test_probe_fails_when_a_provider_does_not_answer(): void
    {
        Http::fake(function ($request) {
            if (str_contains($request->url(), 'api.openai.com')) {
                throw new ConnectionException('timeout');
            }

            return Http::response(['error' => ['type' => 'authentication_error']], 401);
        });

        $this->artisan('ai:probe')
            ->expectsOutputToContain('No se ha podido contactar con OpenAI')
            ->assertFailed();
    }
}
