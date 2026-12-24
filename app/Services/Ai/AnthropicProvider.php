<?php

namespace App\Services\Ai;

use Illuminate\Support\Facades\Http;
use RuntimeException;

class AnthropicProvider implements AiProvider
{
    public function __construct(
        private string $apiKey,
        private string $model,
    ) {}

    public function generate(string $systemPrompt, array $context, string $userPrompt): AiResult
    {
        $response = Http::withHeaders([
            'x-api-key' => $this->apiKey,
            'anthropic-version' => '2023-06-01',
        ])->timeout(60)->post('https://api.anthropic.com/v1/messages', [
            'model' => $this->model,
            'max_tokens' => 2048,
            'system' => $systemPrompt,
            'messages' => [
                ['role' => 'user', 'content' => "DATA (JSON):\n".json_encode($context, JSON_UNESCAPED_UNICODE)."\n\nPERTANYAAN:\n".$userPrompt],
            ],
        ]);

        if ($response->failed()) {
            throw new RuntimeException('Anthropic API error: '.$response->status());
        }

        $usage = $response->json('usage', []);

        return new AiResult(
            text: $response->json('content.0.text', ''),
            tokensUsed: ($usage['input_tokens'] ?? 0) + ($usage['output_tokens'] ?? 0),
        );
    }

    public function extract(string $systemPrompt, string $userPrompt, array $attachments, array $schema): AiResult
    {
        $images = array_map(fn (AiAttachment $attachment) => [
            'type' => 'image',
            'source' => [
                'type' => 'base64',
                'media_type' => $attachment->mimeType,
                'data' => $attachment->base64(),
            ],
        ], $attachments);

        $response = Http::withHeaders([
            'x-api-key' => $this->apiKey,
            'anthropic-version' => '2023-06-01',
        ])->timeout(60)->post('https://api.anthropic.com/v1/messages', [
            'model' => $this->model,
            'max_tokens' => 8192,
            'system' => $systemPrompt,
            'messages' => [
                ['role' => 'user', 'content' => [...$images, ['type' => 'text', 'text' => $userPrompt]]],
            ],
            'output_config' => ['format' => ['type' => 'json_schema', 'schema' => $schema]],
        ]);

        if ($response->failed()) {
            throw new RuntimeException('Anthropic API error: '.$response->status());
        }

        // Hanya `end_turn` yang menjamin balasannya utuh dan sesuai skema.
        if ($response->json('stop_reason') !== 'end_turn') {
            throw new RuntimeException('Anthropic berhenti sebelum selesai: '.($response->json('stop_reason') ?? 'tanpa alasan'));
        }

        $usage = $response->json('usage', []);

        return AiResult::fromJson(
            // Model yang berpikir menaruh blok `thinking` lebih dulu.
            text: collect($response->json('content', []))->firstWhere('type', 'text')['text'] ?? '',
            tokensUsed: ($usage['input_tokens'] ?? 0) + ($usage['output_tokens'] ?? 0),
            model: $response->json('model', $this->model),
            providerLabel: 'Anthropic',
        );
    }
}
