<?php

use App\Services\Ai\AiAttachment;
use App\Services\Ai\AiProvider;
use App\Services\Ai\AiResult;
use App\Services\Ai\AnthropicProvider;
use App\Services\Ai\GeminiProvider;
use App\Services\Ai\OpenAiProvider;
use App\Services\Ai\SumoPodProvider;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

const EXTRACT_SCHEMA = [
    'type' => 'object',
    'properties' => ['total' => ['type' => 'integer']],
    'required' => ['total'],
    'additionalProperties' => false,
];

function extractWith(AiProvider $provider, array $reply): AiResult
{
    Http::fake(['*' => Http::response($reply)]);

    return $provider->extract('sistem', 'baca', [new AiAttachment('image/webp', 'gambar')], EXTRACT_SCHEMA);
}

function openAiReply(string $content, string $finish = 'stop'): array
{
    return ['model' => 'm-1', 'choices' => [['finish_reason' => $finish, 'message' => ['content' => $content]]], 'usage' => ['total_tokens' => 30]];
}

test('AnthropicProvider sends the image and schema, and skips thinking blocks', function () {
    $result = extractWith(new AnthropicProvider('kunci', 'claude-haiku-4-5-20251001'), [
        'model' => 'm-1',
        'stop_reason' => 'end_turn',
        'content' => [['type' => 'thinking', 'thinking' => ''], ['type' => 'text', 'text' => '{"total":5}']],
        'usage' => ['input_tokens' => 10, 'output_tokens' => 20],
    ]);

    expect($result->data)->toBe(['total' => 5])->and($result->tokensUsed)->toBe(30)->and($result->model)->toBe('m-1');

    Http::assertSent(fn (Request $request) => $request['messages'][0]['content'][0]['source'] === [
        'type' => 'base64', 'media_type' => 'image/webp', 'data' => base64_encode('gambar'),
    ] && $request['output_config']['format'] === ['type' => 'json_schema', 'schema' => EXTRACT_SCHEMA]);
});

test('GeminiProvider sends the image and schema, and keeps the key out of the url', function () {
    $result = extractWith(new GeminiProvider('kunci-rahasia', 'gemini-x'), [
        'modelVersion' => 'm-1',
        'candidates' => [['finishReason' => 'STOP', 'content' => ['parts' => [['text' => 'hmm', 'thought' => true], ['text' => '{"total":5}']]]]],
        'usageMetadata' => ['totalTokenCount' => 30],
    ]);

    expect($result->data)->toBe(['total' => 5])->and($result->tokensUsed)->toBe(30)->and($result->model)->toBe('m-1');

    Http::assertSent(fn (Request $request) => ! str_contains($request->url(), 'kunci-rahasia')
        && $request->hasHeader('x-goog-api-key', 'kunci-rahasia')
        && $request['contents'][0]['parts'][0]['inline_data'] === ['mime_type' => 'image/webp', 'data' => base64_encode('gambar')]
        && $request['generationConfig']['responseFormat']['text'] === ['mimeType' => 'APPLICATION_JSON', 'schema' => EXTRACT_SCHEMA]);
});

test('OpenAI-compatible providers send the image and a strict schema', function (AiProvider $provider, string $host) {
    $result = extractWith($provider, openAiReply('{"total":5}'));

    expect($result->data)->toBe(['total' => 5])->and($result->tokensUsed)->toBe(30)->and($result->model)->toBe('m-1');

    Http::assertSent(fn (Request $request) => str_contains($request->url(), $host)
        && $request['messages'][1]['content'][0] === ['type' => 'image_url', 'image_url' => ['url' => 'data:image/webp;base64,'.base64_encode('gambar')]]
        && $request['response_format']['json_schema'] === ['name' => 'extraction', 'strict' => true, 'schema' => EXTRACT_SCHEMA]);
})->with([
    'openai' => [fn () => new OpenAiProvider('k', 'm'), 'api.openai.com'],
    'sumopod' => [fn () => new SumoPodProvider('k', 'm'), 'ai.sumopod.com'],
]);

test('a cut-off or refused reply is never treated as data', function (AiProvider $provider, array $reply) {
    expect(fn () => extractWith($provider, $reply))->toThrow(RuntimeException::class);
})->with([
    'anthropic cut off' => [fn () => new AnthropicProvider('k', 'm'), ['stop_reason' => 'max_tokens', 'content' => [['type' => 'text', 'text' => '{"total":5}']]]],
    'gemini blocked' => [fn () => new GeminiProvider('k', 'm'), ['promptFeedback' => ['blockReason' => 'SAFETY']]],
    'openai cut off' => [fn () => new OpenAiProvider('k', 'm'), openAiReply('{"total":5}', 'length')],
    'openai refusal' => [fn () => new OpenAiProvider('k', 'm'), ['choices' => [['finish_reason' => 'stop', 'message' => ['content' => null, 'refusal' => 'no']]]]],
    'prose instead of json' => [fn () => new SumoPodProvider('k', 'm'), openAiReply('Totalnya lima.')],
]);
