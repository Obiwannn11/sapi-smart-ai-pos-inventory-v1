<?php

namespace App\Services\Ai;

use Illuminate\Support\Facades\Http;
use RuntimeException;

class GeminiProvider implements AiProvider
{
    public function __construct(
        private string $apiKey,
        private string $model,
    ) {}

    public function generate(string $systemPrompt, array $context, string $userPrompt): AiResult
    {
        $prompt = $systemPrompt
            ."\n\nDATA (JSON):\n".json_encode($context, JSON_UNESCAPED_UNICODE)
            ."\n\nPERTANYAAN:\n".$userPrompt;

        $response = Http::timeout(60)
            ->post("https://generativelanguage.googleapis.com/v1beta/models/{$this->model}:generateContent?key={$this->apiKey}", [
                'contents' => [['parts' => [['text' => $prompt]]]],
            ]);

        if ($response->failed()) {
            throw new RuntimeException('Gemini API error: '.$response->status());
        }

        return new AiResult(
            text: $response->json('candidates.0.content.parts.0.text', ''),
            tokensUsed: $response->json('usageMetadata.totalTokenCount'),
        );
    }

    public function extract(string $systemPrompt, string $userPrompt, array $attachments, array $schema): AiResult
    {
        $images = array_map(fn (AiAttachment $attachment) => [
            'inline_data' => ['mime_type' => $attachment->mimeType, 'data' => $attachment->base64()],
        ], $attachments);

        // Kuncinya lewat header, bukan `?key=`: galat koneksi menyebut URL utuh,
        // dan pesan galat di jalur ini disimpan ke `ai_messages.error`.
        $response = Http::withHeaders(['x-goog-api-key' => $this->apiKey])
            ->timeout(60)
            ->post("https://generativelanguage.googleapis.com/v1beta/models/{$this->model}:generateContent", [
                'system_instruction' => ['parts' => [['text' => $systemPrompt]]],
                'contents' => [['parts' => [...$images, ['text' => $userPrompt]]]],
                'generationConfig' => [
                    'responseFormat' => ['text' => ['mimeType' => 'APPLICATION_JSON', 'schema' => $schema]],
                ],
            ]);

        if ($response->failed()) {
            throw new RuntimeException('Gemini API error: '.$response->status());
        }

        if ($response->json('candidates.0.finishReason') !== 'STOP') {
            throw new RuntimeException('Gemini berhenti sebelum selesai: '.($response->json('candidates.0.finishReason') ?? 'tanpa alasan'));
        }

        return AiResult::fromJson(
            text: collect($response->json('candidates.0.content.parts', []))
                ->reject(fn (array $part) => $part['thought'] ?? false)
                ->pluck('text')
                ->implode(''),
            tokensUsed: $response->json('usageMetadata.totalTokenCount'),
            model: $response->json('modelVersion', $this->model),
            providerLabel: 'Gemini',
        );
    }
}
