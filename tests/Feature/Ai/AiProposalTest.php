<?php

use App\Models\AiConversation;
use App\Models\AiMessage;
use App\Models\AiMessageAttachment;
use App\Models\AiProposal;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\StockMovement;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Ai\AiAttachmentReader;
use App\Services\Ai\AiProposalService;
use App\Services\Ai\Proposals\RestockProposal;
use App\Services\StockService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

beforeEach(function () {
    Storage::fake('local');
    Http::preventStrayRequests();

    config(['ai.default' => 'openai', 'ai.free_tier.key' => 'shared-key']);

    $this->tenant = Tenant::factory()->create();
    $this->owner = User::factory()->create(['tenant_id' => $this->tenant->id, 'role' => 'owner']);
    $this->reader = app(AiAttachmentReader::class);
    $this->decisions = app(AiProposalService::class);
});

function receiptLine(array $change = [], ?string $note = null): array
{
    return [
        'change' => array_merge([
            'item_name' => 'SUSU UHT 1L',
            'qty' => 12,
            'unit_cost' => 18500,
            'expiry_date' => '2027-03-01',
        ], $change),
        'note' => $note,
    ];
}

function fakeReceiptReply(array $data): void
{
    Http::fake(['api.openai.com/*' => Http::response([
        'model' => 'gpt-4o-mini-2024-07-18',
        'choices' => [['finish_reason' => 'stop', 'message' => ['content' => json_encode($data)]]],
        'usage' => ['total_tokens' => 900],
    ])]);
}

function openReceipt(): AiConversation
{
    return test()->reader->open(
        test()->owner,
        RestockProposal::KEY,
        [UploadedFile::fake()->image('struk.jpg', 400, 900)],
    );
}

test('reading a receipt stores one pending proposal per line, traceable to the photo', function () {
    fakeReceiptReply(['proposals' => [
        receiptLine(note: 'Satuannya dus, periksa isinya.'),
        receiptLine(['item_name' => 'GULA 1KG', 'qty' => null, 'expiry_date' => null]),
    ]]);

    $reply = $this->reader->read(openReceipt());

    expect($reply->hasFailed())->toBeFalse()
        ->and($reply->model)->toBe('gpt-4o-mini-2024-07-18')
        ->and($reply->tokens_used)->toBe(900)
        ->and($reply->proposals)->toHaveCount(2);

    [$milk, $sugar] = $reply->proposals->all();

    expect($milk->status)->toBe(AiProposal::STATUS_PENDING)
        ->and($milk->tenant_id)->toBe($this->tenant->id)
        ->and($milk->payload['qty'])->toBe(12)
        ->and($milk->note)->toBe('Satuannya dus, periksa isinya.')
        ->and($sugar->payload['qty'])->toBeNull();

    $attachment = $milk->message->conversation->messages->firstWhere('role', AiMessage::ROLE_USER)->attachments->sole();
    Storage::disk('local')->assertExists($attachment->path);

    Http::assertSent(fn ($request) => str_starts_with($request['messages'][1]['content'][0]['image_url']['url'], 'data:image/webp;base64,')
        && $request['response_format']['json_schema']['schema']['required'] === ['proposals']);

    expect(StockMovement::count())->toBe(0);
});

test('a receipt without items is a successful reading with no proposals', function () {
    fakeReceiptReply(['proposals' => []]);

    $reply = $this->reader->read(openReceipt());

    expect($reply->hasFailed())->toBeFalse()
        ->and(AiProposal::count())->toBe(0);
});

test('a reply that breaks the agreed shape stores the raw reply and no proposal at all', function (array $data) {
    fakeReceiptReply($data);

    $reply = $this->reader->read(openReceipt());

    expect($reply->error)->toContain('tidak sesuai bentuk usulan')
        ->and($reply->body)->toBe(json_encode($data))
        ->and($reply->tokens_used)->toBe(900)
        ->and(AiProposal::count())->toBe(0);
})->with([
    'schema ignored by the gateway' => [['items' => []]],
    'one bad line among good ones' => [['proposals' => [receiptLine(), receiptLine(['qty' => 0])]]],
    'impossible date' => [['proposals' => [receiptLine(['expiry_date' => '2027-02-31'])]]],
]);

test('a failed reading is recorded and may be retried', function () {
    Http::fake(['api.openai.com/*' => Http::sequence()
        ->push([], 500)
        ->push(['choices' => [['finish_reason' => 'stop', 'message' => ['content' => json_encode(['proposals' => [receiptLine()]])]]]]),
    ]);

    $conversation = openReceipt();

    expect($this->reader->read($conversation)->error)->toBe('OpenAI API error: 500')
        ->and($this->reader->read($conversation)->proposals)->toHaveCount(1);
});

test('reading the same conversation twice does not duplicate its proposals', function () {
    fakeReceiptReply(['proposals' => [receiptLine()]]);
    $conversation = openReceipt();

    $first = $this->reader->read($conversation);
    $second = $this->reader->read($conversation);

    expect($second->id)->toBe($first->id)
        ->and(AiProposal::count())->toBe(1);
    Http::assertSentCount(1);
});

test('an outlet without the AI feature never reaches the provider', function () {
    Http::fake();
    $this->tenant->update(['ai_enabled' => false]);

    $reply = $this->reader->read(openReceipt());

    expect($reply->error)->toContain('Fitur AI tidak aktif');
    Http::assertNothingSent();
});

test('only images can be opened, and a refused file leaves nothing behind', function () {
    expect(fn () => $this->reader->open($this->owner, RestockProposal::KEY, [
        UploadedFile::fake()->image('struk.jpg'),
        UploadedFile::fake()->create('nota.pdf', 10, 'application/pdf'),
    ]))->toThrow(InvalidArgumentException::class);

    expect(AiConversation::count())->toBe(0)
        ->and(Storage::disk('local')->allFiles())->toBe([]);
});

/**
 * Usulan siap diputuskan beserta varian yang dipilih manusia untuknya.
 *
 * @return array{0: AiProposal, 1: ProductVariant}
 */
function pendingRestock(): array
{
    $message = AiMessage::factory()->assistant()->for(
        AiConversation::factory()->create(['tenant_id' => test()->tenant->id]),
        'conversation',
    )->create();

    $proposal = AiProposal::factory()->for($message, 'message')->create(['payload' => receiptLine()['change']]);
    $variant = ProductVariant::factory()->create([
        'product_id' => Product::factory()->create(['tenant_id' => test()->tenant->id])->id,
        'stock' => 3,
    ]);

    return [$proposal, $variant];
}

function restockWriter(ProductVariant $variant): Closure
{
    return fn (array $change) => app(StockService::class)
        ->restock($variant, $change['qty'], $change['item_name'], $change['expiry_date']);
}

test('accepting unchanged writes through the stock service and links both ways', function () {
    [$proposal, $variant] = pendingRestock();

    // Bentuk dari formulir: angka sebagai teks bukan koreksi manusia.
    $movement = $this->decisions->accept($proposal, $this->owner, array_merge($proposal->payload, ['unit_cost' => '18500.00']), restockWriter($variant));

    expect($proposal->status)->toBe(AiProposal::STATUS_APPLIED)
        ->and($proposal->decided_by)->toBe($this->owner->id)
        ->and($proposal->decided_at)->not->toBeNull()
        ->and($proposal->subject->is($movement))->toBeTrue()
        ->and($movement->aiProposal->is($proposal))->toBeTrue()
        ->and($variant->fresh()->stock)->toBe(15);
});

test('accepting a corrected proposal keeps what the AI said beside what was applied', function () {
    [$proposal, $variant] = pendingRestock();

    $this->decisions->accept($proposal, $this->owner, array_merge($proposal->payload, ['qty' => 10]), restockWriter($variant));

    expect($proposal->status)->toBe(AiProposal::STATUS_EDITED)
        ->and($proposal->payload['qty'])->toBe(12)
        ->and($proposal->applied_payload['qty'])->toBe(10)
        ->and($variant->fresh()->stock)->toBe(13);
});

test('clearing a value the AI filled in counts as a correction', function () {
    [$proposal, $variant] = pendingRestock();

    $this->decisions->accept($proposal, $this->owner, array_merge($proposal->payload, ['expiry_date' => null]), restockWriter($variant));

    expect($proposal->status)->toBe(AiProposal::STATUS_EDITED);
});

test('rejecting writes nothing', function () {
    [$proposal, $variant] = pendingRestock();

    $this->decisions->reject($proposal, $this->owner);

    expect($proposal->status)->toBe(AiProposal::STATUS_REJECTED)
        ->and($proposal->subject)->toBeNull()
        ->and($variant->fresh()->stock)->toBe(3);
});

test('a decided proposal cannot be decided again', function () {
    [$proposal, $variant] = pendingRestock();
    $payload = $proposal->payload;
    $stale = AiProposal::find($proposal->id);

    $this->decisions->accept($proposal, $this->owner, $payload, restockWriter($variant));

    expect(fn () => $this->decisions->accept($stale, $this->owner, $payload, restockWriter($variant)))
        ->toThrow(RuntimeException::class, 'sudah diputuskan')
        ->and($variant->fresh()->stock)->toBe(15);
});

test('a write that fails leaves the proposal pending and nothing written', function () {
    [$proposal, $variant] = pendingRestock();

    $write = function (array $change) use ($variant) {
        restockWriter($variant)($change);

        throw new RuntimeException('gagal di tengah');
    };

    expect(fn () => $this->decisions->accept($proposal, $this->owner, $proposal->payload, $write))->toThrow(RuntimeException::class);

    expect($proposal->fresh()->status)->toBe(AiProposal::STATUS_PENDING)
        ->and($variant->fresh()->stock)->toBe(3)
        ->and(StockMovement::count())->toBe(0);
});

test('invalid human input is refused before anything is written', function () {
    [$proposal, $variant] = pendingRestock();

    expect(fn () => $this->decisions->accept($proposal, $this->owner, array_merge($proposal->payload, ['qty' => -1]), restockWriter($variant)))
        ->toThrow(ValidationException::class);

    expect($proposal->fresh()->status)->toBe(AiProposal::STATUS_PENDING);
});

test('another outlet can neither see nor decide the proposal', function () {
    [$proposal, $variant] = pendingRestock();
    AiMessageAttachment::factory()->for($proposal->message, 'message')->create();
    $stranger = User::factory()->create(['tenant_id' => Tenant::factory()->create()->id, 'role' => 'owner']);

    expect(fn () => $this->decisions->accept($proposal, $stranger, $proposal->payload, restockWriter($variant)))
        ->toThrow(AuthorizationException::class)
        ->and(fn () => $this->decisions->reject($proposal, $stranger))
        ->toThrow(AuthorizationException::class);

    $this->actingAs($stranger);

    expect(AiProposal::count())->toBe(0)
        ->and(AiConversation::count())->toBe(0)
        ->and(AiMessage::count())->toBe(0)
        ->and(AiMessageAttachment::count())->toBe(0);
});
