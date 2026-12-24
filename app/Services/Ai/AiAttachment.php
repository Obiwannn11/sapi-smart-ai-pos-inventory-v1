<?php

namespace App\Services\Ai;

/**
 * Satu gambar yang ikut dikirim ke model, netral-provider.
 */
class AiAttachment
{
    public function __construct(
        public string $mimeType,
        public string $contents,
    ) {}

    public function base64(): string
    {
        return base64_encode($this->contents);
    }

    public function dataUrl(): string
    {
        return "data:{$this->mimeType};base64,{$this->base64()}";
    }
}
