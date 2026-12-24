<?php

namespace App\Services\Ai;

use App\Models\AiProposal;
use App\Models\User;
use App\Services\Ai\Proposals\ProposalTypeRegistry;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use RuntimeException;

/**
 * Satu-satunya pintu yang memutuskan nasib usulan AI ([BL-106]).
 */
class AiProposalService
{
    public function __construct(private readonly ProposalTypeRegistry $types) {}

    /**
     * Terima usulan: tulis perubahannya dan catat asal-usulnya sekaligus.
     *
     * Penulisannya diserahkan ke `$write` karena yang menulis tetap service yang
     * sudah ada (mis. `StockService::restock()`), beserta seluruh jejaknya. Ia
     * berjalan di transaksi yang sama: kalau penulisannya gagal, usulannya tetap
     * `pending`, dan tidak ada baris yang tertulis tanpa tautan ke usulannya.
     *
     * @template TModel of Model
     *
     * @param  array<string, mixed>  $payload  isi final yang disetujui manusia
     * @param  callable(array<string, mixed>): TModel  $write  mengembalikan baris yang tertulis
     * @return TModel
     *
     * @throws \Illuminate\Validation\ValidationException
     */
    public function accept(AiProposal $proposal, User $decider, array $payload, callable $write): Model
    {
        return DB::transaction(function () use ($proposal, $decider, $payload, $write) {
            $locked = $this->lockPending($proposal, $decider);
            $type = $this->types->get($locked->type);

            $final = array_replace(
                array_fill_keys(array_keys($type->properties()), null),
                Validator::make($payload, $type->rules())->validate(),
            );

            $written = $write($final);

            $locked->update([
                'status' => $this->sameChange($locked->payload, $final) ? AiProposal::STATUS_APPLIED : AiProposal::STATUS_EDITED,
                'applied_payload' => $final,
                'decided_by' => $decider->id,
                'decided_at' => now(),
                'subject_type' => $written->getMorphClass(),
                'subject_id' => $written->getKey(),
            ]);

            $proposal->refresh();

            return $written;
        });
    }

    public function reject(AiProposal $proposal, User $decider): void
    {
        DB::transaction(function () use ($proposal, $decider) {
            $this->lockPending($proposal, $decider)->update([
                'status' => AiProposal::STATUS_REJECTED,
                'decided_by' => $decider->id,
                'decided_at' => now(),
            ]);

            $proposal->refresh();
        });
    }

    /**
     * Kunci barisnya supaya dua klik tidak menulis restock dua kali.
     */
    private function lockPending(AiProposal $proposal, User $decider): AiProposal
    {
        $locked = AiProposal::withoutGlobalScopes()->lockForUpdate()->findOrFail($proposal->id);

        if ($locked->tenant_id !== $decider->tenant_id) {
            throw new AuthorizationException('Usulan ini milik outlet lain.');
        }

        if ($locked->status !== AiProposal::STATUS_PENDING) {
            throw new RuntimeException('Usulan ini sudah diputuskan.');
        }

        return $locked;
    }

    /**
     * Angka dibandingkan sebagai angka: formulir mengirim "12000", model 12000.0,
     * dan perbedaan bentuk itu bukan koreksi manusia.
     *
     * @param  array<string, mixed>  $proposed
     * @param  array<string, mixed>  $final
     */
    private function sameChange(array $proposed, array $final): bool
    {
        foreach ($final as $field => $value) {
            $original = $proposed[$field] ?? null;

            $same = is_numeric($original) && is_numeric($value)
                ? (float) $original === (float) $value
                : $original === $value;

            if (! $same) {
                return false;
            }
        }

        return true;
    }
}
