<?php

namespace App\Services\Ai;

use App\Models\AiConversation;
use App\Models\AiMessage;
use App\Models\User;
use App\Services\Ai\Proposals\ProposalType;
use App\Services\Ai\Proposals\ProposalTypeRegistry;
use App\Services\ProofFileService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use InvalidArgumentException;
use RuntimeException;

/**
 * Membaca lampiran dengan AI dan menyimpan hasilnya sebagai usulan ([BL-106]).
 *
 * Satu panggilan, satu balasan JSON. Bukan agent loop, dan itu disengaja.
 *
 * Dua langkah yang terpisah supaya yang lambat bisa dipindah ke antrean:
 * `open()` menyimpan foto di dalam request, `read()` memanggil provider.
 *
 * **`read()` TIDAK menghitung kuota.** Satuannya belum diputuskan ([BL-107]),
 * jadi pemanggil pertama wajib memasangnya sebelum jalur ini dibuka ke pengguna.
 */
class AiAttachmentReader
{
    /** Akar direktori di disk privat, sama dengan bukti bayar. */
    private const ROOT = 'ai-attachments';

    public function __construct(
        private readonly AiProviderFactory $providers,
        private readonly ProofFileService $files,
        private readonly ProposalTypeRegistry $types,
    ) {}

    /**
     * Simpan foto dan pesan pembukanya, tanpa memanggil provider.
     *
     * @param  non-empty-list<UploadedFile>  $images
     */
    public function open(User $user, string $purpose, array $images, ?string $text = null): AiConversation
    {
        $this->types->get($purpose);

        if ($images === []) {
            throw new InvalidArgumentException('Tidak ada lampiran untuk dibaca.');
        }

        foreach ($images as $image) {
            if (! in_array($image->getMimeType(), ['image/jpeg', 'image/png', 'image/webp'], true)) {
                throw new InvalidArgumentException('Lampiran harus berupa gambar JPG, PNG, atau WEBP.');
            }
        }

        $paths = [];

        try {
            foreach ($images as $image) {
                $paths[] = $this->files->store($image, self::ROOT."/{$user->tenant_id}");
            }

            return DB::transaction(function () use ($user, $purpose, $paths, $text) {
                $conversation = AiConversation::create([
                    'tenant_id' => $user->tenant_id,
                    'user_id' => $user->id,
                    'purpose' => $purpose,
                ]);

                $message = $conversation->messages()->create([
                    'tenant_id' => $user->tenant_id,
                    'role' => AiMessage::ROLE_USER,
                    'body' => $text,
                ]);

                foreach ($paths as $path) {
                    // ProofFileService selalu menormalkan gambar jadi WEBP.
                    $message->attachments()->create([
                        'tenant_id' => $user->tenant_id,
                        'path' => $path,
                        'mime_type' => 'image/webp',
                    ]);
                }

                return $conversation;
            });
        } catch (\Throwable $e) {
            foreach ($paths as $path) {
                $this->files->delete($path);
            }

            throw $e;
        }
    }

    /**
     * Panggil provider dan simpan balasannya beserta seluruh usulannya.
     *
     * Kegagalan tidak dilempar melainkan dicatat sebagai pesan ber-`error`, dan
     * boleh diulang. Percakapan yang sudah terbaca tidak dibaca dua kali: job
     * yang diantre ulang akan menggandakan setiap usulannya.
     */
    public function read(AiConversation $conversation): AiMessage
    {
        if ($existing = $this->successfulReply($conversation)) {
            return $existing;
        }

        $result = null;

        try {
            if (! $conversation->tenant->hasFeature('ai')) {
                throw new RuntimeException('Fitur AI tidak aktif untuk outlet ini.');
            }

            $type = $this->types->get($conversation->purpose);
            $question = $conversation->messages()->where('role', AiMessage::ROLE_USER)->with('attachments')->firstOrFail();

            $result = $this->providers->for($conversation->tenant)->extract(
                $type->systemPrompt(),
                $question->body ?: 'Baca lampiran ini.',
                $question->attachments->map(fn ($attachment) => new AiAttachment(
                    $attachment->mime_type,
                    $this->files->disk()->get($attachment->path)
                        ?? throw new RuntimeException('Berkas lampiran tidak ditemukan.'),
                ))->all(),
                $this->schemaFor($type),
            );

            $proposals = $this->validated($type, $result->data ?? []);
        } catch (\Throwable $e) {
            return $conversation->messages()->create([
                'tenant_id' => $conversation->tenant_id,
                'role' => AiMessage::ROLE_ASSISTANT,
                'body' => $result?->text,
                'error' => $e->getMessage(),
                'model' => $result?->model,
                'tokens_used' => $result?->tokensUsed,
            ]);
        }

        return DB::transaction(function () use ($conversation, $type, $result, $proposals) {
            AiConversation::withoutGlobalScopes()->lockForUpdate()->findOrFail($conversation->id);

            if ($existing = $this->successfulReply($conversation)) {
                return $existing;
            }

            $reply = $conversation->messages()->create([
                'tenant_id' => $conversation->tenant_id,
                'role' => AiMessage::ROLE_ASSISTANT,
                'body' => $result->text,
                'model' => $result->model,
                'tokens_used' => $result->tokensUsed,
            ]);

            foreach ($proposals as $proposal) {
                $reply->proposals()->create([
                    'tenant_id' => $conversation->tenant_id,
                    'type' => $type->key(),
                    'payload' => $proposal['change'],
                    'note' => $proposal['note'] ?? null,
                ]);
            }

            return $reply;
        });
    }

    private function successfulReply(AiConversation $conversation): ?AiMessage
    {
        return $conversation->messages()
            ->where('role', AiMessage::ROLE_ASSISTANT)
            ->whereNull('error')
            ->first();
    }

    /**
     * @return array<string, mixed>
     */
    private function schemaFor(ProposalType $type): array
    {
        return $this->object([
            'proposals' => [
                'type' => 'array',
                'items' => $this->object([
                    'change' => $this->object($type->properties()),
                    'note' => ['type' => ['string', 'null']],
                ]),
            ],
        ]);
    }

    /**
     * @param  array<string, mixed>  $properties
     * @return array<string, mixed>
     */
    private function object(array $properties): array
    {
        return [
            'type' => 'object',
            'properties' => $properties,
            'required' => array_keys($properties),
            'additionalProperties' => false,
        ];
    }

    /**
     * Balasan yang satu barisnya tidak sah ditolak SELURUHNYA.
     *
     * Membuang barisnya diam-diam akan terbaca sebagai struk yang lebih pendek,
     * dan barang yang hilang tidak akan dicari siapa pun.
     *
     * @param  array<string, mixed>  $data
     * @return list<array{change: array<string, mixed>, note?: string|null}>
     */
    private function validated(ProposalType $type, array $data): array
    {
        $rules = [
            'proposals' => ['present', 'array', 'list'],
            'proposals.*.change' => ['required', 'array'],
            'proposals.*.note' => ['nullable', 'string'],
        ];

        foreach ($type->rules() as $field => $fieldRules) {
            $rules["proposals.*.change.{$field}"] = $fieldRules;
        }

        $validator = Validator::make($data, $rules);

        if ($validator->fails()) {
            throw new RuntimeException('Balasan AI tidak sesuai bentuk usulan: '.$validator->errors()->first());
        }

        $empty = array_fill_keys(array_keys($type->properties()), null);

        return array_map(fn (array $proposal) => [
            'change' => array_replace($empty, array_intersect_key($proposal['change'], $empty)),
            'note' => $proposal['note'] ?? null,
        ], $data['proposals']);
    }
}
