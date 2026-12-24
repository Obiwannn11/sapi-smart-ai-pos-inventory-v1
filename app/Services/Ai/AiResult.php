<?php

namespace App\Services\Ai;

/**
 * DTO netral-provider untuk hasil pemanggilan LLM.
 */
class AiResult
{
    /**
     * @param  array<string, mixed>|null  $data  Balasan terurai; hanya terisi oleh `extract()`
     */
    public function __construct(
        public string $text,
        public ?int $tokensUsed = null,
        public ?array $data = null,
        public ?string $model = null,
    ) {}

    /**
     * Rakit hasil dari balasan yang dijanjikan berupa objek JSON.
     *
     * Tetap diperiksa meski skemanya sudah dikirim: gateway yang
     * OpenAI-compatible boleh mengabaikan `response_format` tanpa mengeluh.
     */
    public static function fromJson(string $text, ?int $tokensUsed, ?string $model, string $providerLabel): self
    {
        $data = json_decode($text, true);

        if (! is_array($data) || array_is_list($data)) {
            throw new \RuntimeException("{$providerLabel} tidak membalas dengan objek JSON.");
        }

        return new self($text, $tokensUsed, $data, $model);
    }
}
