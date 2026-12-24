<?php

namespace App\Services\Ai;

use Illuminate\Support\Facades\Http;
use RuntimeException;

class OpenAiProvider implements AiProvider
{
    public function __construct(
        protected string $apiKey,
        protected string $model,
    ) {}

    public function generate(string $systemPrompt, array $context, string $userPrompt): AiResult
    {
        $response = Http::withToken($this->apiKey)
            ->timeout(60)
            ->post($this->endpoint(), [
                'model' => $this->model,
                'messages' => [
                    ['role' => 'system', 'content' => $systemPrompt],
                    ['role' => 'user', 'content' => "DATA (JSON):\n".json_encode($context, JSON_UNESCAPED_UNICODE)."\n\nPERTANYAAN:\n".$userPrompt],
                ],
            ]);

        if ($response->failed()) {
            throw new RuntimeException($this->providerLabel().' API error: '.$response->status());
        }

        return new AiResult(
            text: $response->json('choices.0.message.content', ''),
            tokensUsed: $response->json('usage.total_tokens'),
        );
    }

    public function extract(string $systemPrompt, string $userPrompt, array $attachments, array $schema): AiResult
    {
        $images = array_map(fn (AiAttachment $attachment) => [
            'type' => 'image_url',
            'image_url' => ['url' => $attachment->dataUrl()],
        ], $attachments);

        $response = Http::withToken($this->apiKey)
            ->timeout(60)
            ->post($this->endpoint(), [
                'model' => $this->model,
                'messages' => [
                    ['role' => 'system', 'content' => $systemPrompt],
                    ['role' => 'user', 'content' => [...$images, ['type' => 'text', 'text' => $userPrompt]]],
                ],
                'response_format' => [
                    'type' => 'json_schema',
                    'json_schema' => ['name' => 'extraction', 'strict' => true, 'schema' => $schema],
                ],
            ]);

        if ($response->failed()) {
            throw new RuntimeException($this->providerLabel().' API error: '.$response->status());
        }

        if (filled($response->json('choices.0.message.refusal'))) {
            throw new RuntimeException($this->providerLabel().' menolak membaca lampiran ini.');
        }

        if ($response->json('choices.0.finish_reason') !== 'stop') {
            throw new RuntimeException($this->providerLabel().' berhenti sebelum selesai: '.($response->json('choices.0.finish_reason') ?? 'tanpa alasan'));
        }

        return AiResult::fromJson(
            text: (string) $response->json('choices.0.message.content', ''),
            tokensUsed: $response->json('usage.total_tokens'),
            model: $response->json('model', $this->model),
            providerLabel: $this->providerLabel(),
        );
    }

    /**
     * Endpoint chat completions. Provider yang OpenAI-compatible cukup override ini.
     */
    protected function endpoint(): string
    {
        return 'https://api.openai.com/v1/chat/completions';
    }

    /**
     * Label provider untuk pesan error.
     */
    protected function providerLabel(): string
    {
        return 'OpenAI';
    }
}
